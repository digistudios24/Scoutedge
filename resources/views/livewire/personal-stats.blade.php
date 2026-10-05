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
        ['label' => 'NFL', 'rate' => $bySport['NFL'] ?? null],
    ];
    // SSOT amended 2026-09-11: only 1-day and 2-day conversion windows exist.
    $windowRows = [
        ['label' => '1 day',  'rate' => $byWindow[1] ?? null],
        ['label' => '2 days', 'rate' => $byWindow[2] ?? null],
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
    $fmtPct = fn (?float $r) => $r === null ? '-' : number_format($r * 100, 0) . '%';
@endphp

<div>
    {{-- =============================================================
         Header block, eyebrow + accent-italic title + segmented control.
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

        {{-- =============================================================
             BANKROLL TREND · CLV OVERLAY (feature: 2026-10-02)

             Rudebets sells projections. ScoutEdge sells PROOF the user
             beats the close. This section is deliberately the top-of-page
             block above "Where your edge actually is", it's the single
             number a sharp bettor looks at first.

             Reads BankrollTrendService (fail-soft, empty on any read
             error). Below the MIN_CLV_FLAGS threshold we show an
             onboarding empty state pointing the user at the Decided
             page's inline close-odds input.

             Chart is handrolled inline SVG, two polylines (ROI green,
             CLV amber), dotted zero reference, dual y-axis labels. No
             new JS dependency.
             ============================================================= --}}
        @php
            $trendData   = $this->bankrollTrend;
            $trendPoints = $trendData['points'] ?? [];
            $trendKpis   = $trendData['kpis']   ?? [
                'current_roi'    => null,
                'avg_clv'        => null,
                'flags_graded'   => 0,
                'flags_with_clv' => 0,
            ];
            $trendReady  = $trendKpis['flags_with_clv'] >= \App\Services\Stats\BankrollTrendService::MIN_CLV_FLAGS;

            // Chart geometry, SVG viewBox is a logical coord space; the
            // outer wrapper handles responsive sizing via width:100%.
            $chartW   = 720;
            $chartH   = 220;
            $padL     = 44;   // room for ROI axis labels (left)
            $padR     = 44;   // room for CLV axis labels (right)
            $padT     = 16;
            $padB     = 28;
            $plotW    = $chartW - $padL - $padR;
            $plotH    = $chartH - $padT - $padB;

            // Compute ROI / CLV bounds. Pad symmetrically around zero so
            // the dotted zero reference line is actually visible in the
            // middle rather than mashed against an axis.
            $roiVals = array_map(fn ($p) => (float) $p['cum_roi'], $trendPoints);
            $clvVals = array_filter(array_map(fn ($p) => $p['rolling_clv'], $trendPoints), fn ($v) => $v !== null);

            $roiAbs = $roiVals === [] ? 10.0 : max(array_map('abs', $roiVals));
            $clvAbs = $clvVals === [] ? 5.0  : max(array_map('abs', $clvVals));
            // Nudge to a minimum so flat early series don't collapse to zero.
            $roiAbs = max($roiAbs, 5.0);
            $clvAbs = max($clvAbs, 2.0);

            $n = count($trendPoints);

            $xOf = function (int $i) use ($n, $padL, $plotW) {
                if ($n <= 1) return $padL + $plotW / 2;
                return $padL + ($i / ($n - 1)) * $plotW;
            };
            $yRoi = function (float $v) use ($roiAbs, $padT, $plotH) {
                // Map [-roiAbs, +roiAbs] → [plotBottom, plotTop]
                $norm = ($v + $roiAbs) / (2 * $roiAbs);
                return $padT + (1 - $norm) * $plotH;
            };
            $yClv = function (float $v) use ($clvAbs, $padT, $plotH) {
                $norm = ($v + $clvAbs) / (2 * $clvAbs);
                return $padT + (1 - $norm) * $plotH;
            };

            $roiPoly = '';
            $clvPoly = '';
            foreach ($trendPoints as $i => $p) {
                $roiPoly .= sprintf('%s,%s ', number_format($xOf($i), 2, '.', ''), number_format($yRoi((float) $p['cum_roi']), 2, '.', ''));
                if ($p['rolling_clv'] !== null) {
                    $clvPoly .= sprintf('%s,%s ', number_format($xOf($i), 2, '.', ''), number_format($yClv((float) $p['rolling_clv']), 2, '.', ''));
                }
            }
            $roiPoly = trim($roiPoly);
            $clvPoly = trim($clvPoly);

            $zeroY = $padT + $plotH / 2;

            // X-axis endpoint labels, human dates.
            $firstDate = $trendPoints[0]['date']            ?? null;
            $lastDate  = $trendPoints[$n - 1]['date'] ?? null;
            $firstLbl  = $firstDate ? \Illuminate\Support\Carbon::parse($firstDate)->isoFormat('MMM D') : '';
            $lastLbl   = $lastDate  ? \Illuminate\Support\Carbon::parse($lastDate)->isoFormat('MMM D')  : '';

            // Verdict copy, plain-language takeaway driven by avg CLV.
            $avgClv  = $trendKpis['avg_clv'];
            if ($avgClv === null) {
                $verdict = null;
            } elseif ($avgClv > 1.0) {
                $verdict = "You're beating the market. Keep going.";
            } elseif ($avgClv >= 0.0) {
                $verdict = "You're close to even with the market. The pattern work is where edge comes from here.";
            } else {
                $verdict = "You're losing to the close. Review which factor combos you overpay on.";
            }

            $roiKpi = $trendKpis['current_roi'];
            $roiKpiStr = $roiKpi === null ? '-' : ($roiKpi >= 0 ? '+' : '') . number_format($roiKpi, 1) . '%';
            $roiKpiColor = $roiKpi === null ? 'text-mid' : ($roiKpi >= 0 ? 'green' : 'red');

            $clvKpiStr = $avgClv === null ? '-' : ($avgClv >= 0 ? '+' : '') . number_format($avgClv, 2) . '%';
            $clvKpiColor = $avgClv === null ? 'text-mid' : ($avgClv >= 0 ? 'green' : 'red');
        @endphp

        <section
            class="rounded-r14 border border-border-soft bg-slate/50 p-5"
            aria-label="Bankroll trend with closing-line-value overlay"
        >
            {{-- Header --}}
            <div>
                <div class="font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
                    The Scouting Log · Proof
                </div>
                <h2 class="mt-1 text-[19px] md:text-[22px] font-semibold tracking-tight text-text">
                    Your bankroll
                </h2>
                <p class="mt-1 text-meta text-text-mid max-w-md">
                    ROI vs the closing line, trailing {{ $range }} days.
                </p>
            </div>

            {{-- KPI tiles --}}
            <div class="mt-4 grid grid-cols-3 gap-3 border-t border-border-soft pt-4">
                <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                    <x-metric-tile
                        :value="$roiKpiStr"
                        label="Current ROI"
                        :color="$roiKpiColor"
                    />
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                    <x-metric-tile
                        :value="$clvKpiStr"
                        label="Avg CLV%"
                        :color="$clvKpiColor"
                    />
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                    <x-metric-tile
                        :value="(string) $trendKpis['flags_graded']"
                        label="Flags graded"
                    />
                </div>
            </div>

            {{-- Chart / empty state --}}
            @if ($trendReady && $trendPoints !== [])
                <div class="mt-4">
                    <svg
                        viewBox="0 0 {{ $chartW }} {{ $chartH }}"
                        preserveAspectRatio="none"
                        class="w-full h-auto"
                        role="img"
                        aria-label="Cumulative ROI (green) and rolling 10-flag CLV percent (amber) over the selected window"
                    >
                        {{-- Plot frame --}}
                        <rect x="{{ $padL }}" y="{{ $padT }}" width="{{ $plotW }}" height="{{ $plotH }}"
                              fill="none" stroke="rgba(255,255,255,0.04)" />

                        {{-- Zero reference line --}}
                        <line x1="{{ $padL }}" y1="{{ $zeroY }}" x2="{{ $padL + $plotW }}" y2="{{ $zeroY }}"
                              stroke="rgba(255,255,255,0.18)" stroke-width="1" stroke-dasharray="3 4" />
                        <text x="{{ $padL + $plotW + 4 }}" y="{{ $zeroY + 3 }}"
                              fill="#6B7A99" font-size="9" font-family="monospace">0</text>

                        {{-- Left axis labels (ROI%) --}}
                        <text x="{{ $padL - 6 }}" y="{{ $padT + 8 }}"
                              text-anchor="end" fill="#00FF87" font-size="10" font-family="monospace">
                            +{{ number_format($roiAbs, 0) }}%
                        </text>
                        <text x="{{ $padL - 6 }}" y="{{ $padT + $plotH }}"
                              text-anchor="end" fill="#00FF87" font-size="10" font-family="monospace">
                            -{{ number_format($roiAbs, 0) }}%
                        </text>
                        <text x="{{ $padL - 6 }}" y="{{ $chartH - 6 }}"
                              text-anchor="end" fill="#4D5568" font-size="9" font-family="monospace">
                            ROI
                        </text>

                        {{-- Right axis labels (CLV%) --}}
                        <text x="{{ $padL + $plotW + 6 }}" y="{{ $padT + 8 }}"
                              fill="#FFB547" font-size="10" font-family="monospace">
                            +{{ number_format($clvAbs, 1) }}%
                        </text>
                        <text x="{{ $padL + $plotW + 6 }}" y="{{ $padT + $plotH }}"
                              fill="#FFB547" font-size="10" font-family="monospace">
                            -{{ number_format($clvAbs, 1) }}%
                        </text>
                        <text x="{{ $padL + $plotW + 6 }}" y="{{ $chartH - 6 }}"
                              fill="#4D5568" font-size="9" font-family="monospace">
                            CLV
                        </text>

                        {{-- X-axis endpoint labels --}}
                        <text x="{{ $padL }}" y="{{ $chartH - 6 }}"
                              fill="#4D5568" font-size="9" font-family="monospace">{{ $firstLbl }}</text>
                        <text x="{{ $padL + $plotW }}" y="{{ $chartH - 6 }}"
                              text-anchor="end" fill="#4D5568" font-size="9" font-family="monospace">{{ $lastLbl }}</text>

                        {{-- ROI polyline --}}
                        @if ($roiPoly !== '')
                            <polyline points="{{ $roiPoly }}" fill="none" stroke="#00FF87" stroke-width="2"
                                      stroke-linejoin="round" stroke-linecap="round" />
                        @endif

                        {{-- CLV polyline (may be a subset of points, fine, SVG draws what it has) --}}
                        @if ($clvPoly !== '')
                            <polyline points="{{ $clvPoly }}" fill="none" stroke="#FFB547" stroke-width="2"
                                      stroke-linejoin="round" stroke-linecap="round" stroke-dasharray="0" opacity="0.9" />
                        @endif
                    </svg>

                    {{-- Legend --}}
                    <div class="mt-2 flex items-center gap-5 text-nano uppercase tracking-widest text-text-dim">
                        <span class="inline-flex items-center gap-1.5">
                            <span class="inline-block w-3 h-[2px] rounded-full" style="background:#00FF87"></span>
                            Cumulative ROI
                        </span>
                        <span class="inline-flex items-center gap-1.5">
                            <span class="inline-block w-3 h-[2px] rounded-full" style="background:#FFB547"></span>
                            Rolling CLV% (last 10)
                        </span>
                    </div>

                    @if ($verdict !== null)
                        <p class="mt-3 text-meta text-text-mid">{{ $verdict }}</p>
                    @endif
                </div>
            @else
                {{-- Onboarding / empty state. The DecidedFlags page carries
                     the inline close-odds input the user needs. --}}
                <div class="mt-4 rounded-r10 border border-dashed border-border-soft bg-slate-mid/20 p-5 text-center">
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">
                        Not enough data yet
                    </div>
                    <p class="mt-2 text-meta text-text-mid max-w-md mx-auto">
                        Log {{ \App\Services\Stats\BankrollTrendService::MIN_CLV_FLAGS }} graded flags with closing odds and
                        your bankroll + CLV trend will light up here. Add close odds on the
                        <a href="{{ \Illuminate\Support\Facades\Route::has('flags.history') ? route('flags.history') : '#' }}" class="text-green hover:underline">Decided</a>
                        page: each row has an inline input next to the result.
                    </p>
                    <p class="mt-2 text-nano uppercase tracking-widest text-text-dim">
                        {{ $trendKpis['flags_with_clv'] }} of {{ \App\Services\Stats\BankrollTrendService::MIN_CLV_FLAGS }} with close odds · {{ $trendKpis['flags_graded'] }} graded
                    </p>
                </div>
            @endif
        </section>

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
                :emptyCopy="'Data building, ' . (int) $totals['decided'] . ' of 10 flags decided.'"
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
                                <span class="font-mono text-[14px] font-semibold text-[#4D5568]">, </span>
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
                                    <span class="font-mono text-[13px] font-semibold text-[#4D5568]">, </span>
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

        {{-- Bankroll tile, running units P&L over the range. Reads null-
             safe: flags without a staked amount are excluded from the
             denominator so historical un-staked flags don't skew the
             number. --}}
        @php
            $bank = $this->bankroll;
            $bankTone = $bank['units'] > 0 ? 'text-green' : ($bank['units'] < 0 ? 'text-red' : 'text-text');
            $bankSign = $bank['units'] > 0 ? '+' : '';
        @endphp
        @if($bank['decided'] > 0)
            <section class="rounded-xl px-5 py-4 flex items-center justify-between gap-4"
                     style="background: rgba(0,255,135,0.04); border: 1px solid rgba(0,255,135,0.15);"
                     aria-label="Bankroll units result">
                <div>
                    <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#00FF87]">
                        Bankroll · {{ $range }}d
                    </div>
                    <div class="text-meta text-text-mid mt-1">
                        {{ $bank['decided'] }} staked flag{{ $bank['decided'] === 1 ? '' : 's' }} decided
                    </div>
                </div>
                <div class="text-right">
                    <div class="font-mono text-[22px] font-semibold {{ $bankTone }}" style="letter-spacing:-0.02em;">
                        {{ $bankSign }}{{ number_format($bank['units'], 2) }}u
                    </div>
                    <div class="text-nano uppercase tracking-widest text-text-dim mt-0.5">
                        Units
                    </div>
                </div>
            </section>
        @endif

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
                        <span class="font-mono text-[22px] font-semibold text-[#4D5568]">, </span>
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

        {{-- Players you read well / you fade yourself on. Groups decided
             flags by player_name across the current window and surfaces
             the top-5 best + bottom-5 worst with a 3-flag minimum. Zero
             data → section hidden (no empty bars). --}}
        @php $byPlayer = $this->byPlayer; @endphp
        @if($byPlayer['hot'] !== [] || $byPlayer['cold'] !== [])
            <section class="mt-6 rounded-r14 border border-border-soft bg-slate/50 p-5">
                <div class="mb-4">
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
                        The Scouting Log · By player
                    </div>
                    <h2 class="mt-1 text-[19px] md:text-[22px] font-semibold tracking-tight text-text">
                        Where your edge actually is
                    </h2>
                    <p class="mt-1 text-meta text-text-mid max-w-md">
                        Hit rate on players you've logged ≥ 3 flags on, last {{ $range }} days.
                        Focus on the hot side, fade yourself on the cold side.
                    </p>
                </div>

                <div class="grid md:grid-cols-2 gap-4">
                    {{-- Hot players --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-green tracking-[0.14em] uppercase mb-2">
                            You read these well
                        </div>
                        @forelse($byPlayer['hot'] as $row)
                            <div class="flex items-center gap-2 py-1.5">
                                <span class="flex-1 min-w-0 text-meta text-text truncate">{{ $row['name'] }}</span>
                                <div class="hidden sm:block h-1.5 w-20 rounded-full bg-slate-mid overflow-hidden" aria-hidden="true">
                                    <div class="h-full rounded-full bg-green"
                                         style="width: {{ max(4, min(100, $row['rate'] * 100)) }}%"></div>
                                </div>
                                <span class="font-mono text-mono-sm text-green w-11 text-right">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </span>
                                <span class="font-mono text-nano text-text-dim w-12 text-right tabular-nums">
                                    {{ $row['hits'] }}/{{ $row['decided'] }}
                                </span>
                            </div>
                        @empty
                            <div class="text-nano uppercase tracking-widest text-text-dim">
                                Not enough data yet.
                            </div>
                        @endforelse
                    </div>

                    {{-- Cold players --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-red tracking-[0.14em] uppercase mb-2">
                            You should fade yourself
                        </div>
                        @forelse($byPlayer['cold'] as $row)
                            <div class="flex items-center gap-2 py-1.5">
                                <span class="flex-1 min-w-0 text-meta text-text truncate">{{ $row['name'] }}</span>
                                <div class="hidden sm:block h-1.5 w-20 rounded-full bg-slate-mid overflow-hidden" aria-hidden="true">
                                    <div class="h-full rounded-full bg-red"
                                         style="width: {{ max(4, min(100, $row['rate'] * 100)) }}%"></div>
                                </div>
                                <span class="font-mono text-mono-sm text-red w-11 text-right">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </span>
                                <span class="font-mono text-nano text-text-dim w-12 text-right tabular-nums">
                                    {{ $row['hits'] }}/{{ $row['decided'] }}
                                </span>
                            </div>
                        @empty
                            <div class="text-nano uppercase tracking-widest text-text-dim">
                                Not enough data yet.
                            </div>
                        @endforelse
                    </div>
                </div>
            </section>
        @endif

        {{-- =============================================================
             MY PATTERNS · factor-combo hit rates on the user's own log.

             Strategic surface. Rudebets sells projections (one number per
             player, same for everyone). ScoutEdge mines THIS user's log
             for which 2-3 factor COMBINATIONS they personally hit on and
             which ones they personally fade. A projection-based rival
             structurally cannot copy it, they have no user log.

             Combos never cross sports; min sample 5; top-5 each side.
             Hidden when neither side has qualifying combos (early-log
             state); showing stale/empty bars here would undermine the
             whole premise.
             ============================================================= --}}
        @php
            $patterns     = $this->myPatterns;
            $hotPatterns  = $patterns['hot']  ?? [];
            $coldPatterns = $patterns['cold'] ?? [];
            $hasPatterns  = $hotPatterns !== [] || $coldPatterns !== [];

            // Sport chip colors, mirror the existing /today sport
            // palette so the chip reads consistently with every other
            // sport badge in the app.
            $sportChip = [
                'MLB' => ['bg' => 'rgba(0,255,135,0.08)',  'fg' => '#00FF87', 'bd' => 'rgba(0,255,135,0.25)'],
                'NFL' => ['bg' => 'rgba(255,176,0,0.08)',  'fg' => '#FFB000', 'bd' => 'rgba(255,176,0,0.25)'],
                'NHL' => ['bg' => 'rgba(136,153,187,0.1)', 'fg' => '#8899BB', 'bd' => 'rgba(136,153,187,0.3)'],
                'NBA' => ['bg' => 'rgba(236,112,0,0.08)',  'fg' => '#EC7000', 'bd' => 'rgba(236,112,0,0.25)'],
            ];

            // One readable chip-stack line per row ("hitter's park + wind out + warm weather").
            $comboLabel = function (array $combo): string {
                $parts = [];
                foreach ($combo as $entry) {
                    $parts[] = \App\Services\Patterns\PatternMiningService::labelFor((string) ($entry['factor'] ?? ''));
                }
                return implode(' + ', $parts);
            };
        @endphp

        @if($hasPatterns)
            <section class="mt-6 rounded-r14 border border-border-soft bg-slate/50 p-5"
                     aria-label="My patterns, factor combo hit rates">
                {{-- Header --}}
                <div class="mb-4">
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
                        The Scouting Log · Patterns
                    </div>
                    <h2 class="mt-1 text-[19px] md:text-[22px] font-semibold tracking-tight text-text">
                        The combinations you actually win on
                    </h2>
                    <p class="mt-1 text-meta text-text-mid max-w-lg">
                        Factor combos from your logged flags, {{ $range }} days.
                        {{ \App\Services\Patterns\PatternMiningService::MIN_SAMPLE }}-flag minimum per combo, anything less is noise.
                    </p>
                </div>

                <div class="grid md:grid-cols-2 gap-4">
                    {{-- Hot combos --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-green tracking-[0.14em] uppercase mb-3">
                            Keep going on these
                        </div>
                        @forelse($hotPatterns as $row)
                            @php $chip = $sportChip[$row['sport']] ?? ['bg' => 'rgba(255,255,255,0.05)', 'fg' => '#B8C0D0', 'bd' => 'rgba(255,255,255,0.08)']; @endphp
                            <div class="flex items-center gap-2 py-2 border-b border-border-soft/50 last:border-0">
                                <span class="shrink-0 inline-flex items-center font-mono text-nano font-semibold tracking-[0.1em] uppercase px-1.5 py-0.5 rounded"
                                      style="background: {{ $chip['bg'] }}; color: {{ $chip['fg'] }}; border: 1px solid {{ $chip['bd'] }};">
                                    {{ $row['sport'] }}
                                </span>
                                <span class="flex-1 min-w-0 text-meta text-text truncate" title="{{ $comboLabel($row['combo']) }}">
                                    {{ $comboLabel($row['combo']) }}
                                </span>
                                <span class="font-mono text-mono-sm text-green w-11 text-right">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </span>
                                <span class="font-mono text-nano text-text-dim w-12 text-right tabular-nums">
                                    {{ $row['hits'] }}/{{ $row['decided'] }}
                                </span>
                            </div>
                        @empty
                            <div class="text-nano uppercase tracking-widest text-text-dim">
                                No hot combos clear the sample bar yet.
                            </div>
                        @endforelse
                    </div>

                    {{-- Cold combos --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-red tracking-[0.14em] uppercase mb-3">
                            Fade yourself here
                        </div>
                        @forelse($coldPatterns as $row)
                            @php $chip = $sportChip[$row['sport']] ?? ['bg' => 'rgba(255,255,255,0.05)', 'fg' => '#B8C0D0', 'bd' => 'rgba(255,255,255,0.08)']; @endphp
                            <div class="flex items-center gap-2 py-2 border-b border-border-soft/50 last:border-0">
                                <span class="shrink-0 inline-flex items-center font-mono text-nano font-semibold tracking-[0.1em] uppercase px-1.5 py-0.5 rounded"
                                      style="background: {{ $chip['bg'] }}; color: {{ $chip['fg'] }}; border: 1px solid {{ $chip['bd'] }};">
                                    {{ $row['sport'] }}
                                </span>
                                <span class="flex-1 min-w-0 text-meta text-text truncate" title="{{ $comboLabel($row['combo']) }}">
                                    {{ $comboLabel($row['combo']) }}
                                </span>
                                <span class="font-mono text-mono-sm text-red w-11 text-right">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </span>
                                <span class="font-mono text-nano text-text-dim w-12 text-right tabular-nums">
                                    {{ $row['hits'] }}/{{ $row['decided'] }}
                                </span>
                            </div>
                        @empty
                            <div class="text-nano uppercase tracking-widest text-text-dim">
                                No cold combos clear the sample bar yet.
                            </div>
                        @endforelse
                    </div>
                </div>
            </section>
        @else
            <section class="mt-6 rounded-r14 border border-dashed border-border-soft bg-slate/30 p-5 text-center"
                     aria-label="My patterns, not enough data yet">
                <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase">
                    The Scouting Log · Patterns
                </div>
                <p class="mt-2 text-meta text-text-mid max-w-md mx-auto">
                    Not enough patterns yet, this sharpens as you log more flags.
                </p>
            </section>
        @endif

        {{-- ===================================================================
             ENGINE CALIBRATION, a separate proof surface, SIBLING to the CLV +
             Streak row above (not a child of that grid, which caused a squashed
             half-width render at md+). The blocks above measure how the OWNER
             is doing (Flags they logged). This block measures how the /today
             ENGINE is doing (top-8 podium picks + automatic HR/TD grading via
             slate_snapshots). Both are needed, a hot bettor doesn't validate
             a broken formula, and a broken formula doesn't invalidate a hot
             bettor.
             =================================================================== --}}
            @php
                $eng = $this->engineOverall;
                $tiers = $this->engineByTier;
                $heat  = $this->engineByVegasHeat;
                $ranks = $this->engineByRank;
                $engRatePct = $eng['rate'] !== null ? number_format($eng['rate'] * 100, 1) : null;
                $minSample = \App\Services\Stats\EngineCalibrationService::MIN_SAMPLE;

                $tierOrder = ['elite', 'target', 'watch', 'avoid'];
                $tierColor = [
                    'elite'  => '#00FF87',
                    'target' => '#FFB000',
                    'watch'  => '#8899BB',
                    'avoid'  => '#FF5C5C',
                ];
                $heatOrder = ['hot', 'warm', 'cool', 'unknown'];
                $heatColor = [
                    'hot'     => '#00FF87',
                    'warm'    => '#FFB000',
                    'cool'    => '#8899BB',
                    'unknown' => '#4A5568',
                ];
                $rankOrder = ['1', '2-3', '4-8'];
            @endphp

            <section class="mt-6 rounded-r14 border border-border-soft bg-slate/50 p-5">
                {{-- Header --}}
                <div class="flex flex-col md:flex-row md:items-start md:justify-between gap-3">
                    <div class="min-w-0">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
                            The Scouting Log · Engine
                        </div>
                        <h2 class="mt-1 text-[19px] md:text-[22px] font-semibold tracking-tight text-text">
                            Engine Calibration
                        </h2>
                        <p class="mt-1 text-meta text-text-mid max-w-md">
                            How often the /today podium's own picks actually score. Reads graded
                            snapshots, independent of your logged flags. Last {{ $range }} days.
                        </p>
                    </div>

                    {{-- Sport toggle --}}
                    <div class="inline-flex items-center gap-1 rounded-r10 bg-slate-mid/60 border border-border-soft p-1 shrink-0 self-start">
                        @foreach(['mlb' => 'MLB', 'nba' => 'NBA', 'nfl' => 'NFL', 'nhl' => 'NHL'] as $key => $label)
                            <button
                                type="button"
                                wire:click="setCalibrationSport('{{ $key }}')"
                                @class([
                                    'px-2.5 py-1 rounded-r7 text-[11px] font-semibold tracking-widest uppercase transition-colors',
                                    'bg-green/15 text-green' => $calibrationSport === $key,
                                    'text-text-mid hover:text-text' => $calibrationSport !== $key,
                                ])
                            >{{ $label }}</button>
                        @endforeach
                    </div>
                </div>

                {{-- Overall --}}
                <div class="mt-4 flex items-baseline gap-4 border-t border-border-soft pt-4">
                    <div>
                        <div class="text-nano uppercase tracking-widest text-text-dim">Overall Strike Rate</div>
                        <div class="mt-1 font-mono text-[26px] font-semibold {{ ($eng['rate'] ?? 0) >= 0.30 ? 'text-green' : 'text-text' }}" style="letter-spacing:-0.02em;">
                            {{ $engRatePct !== null ? $engRatePct.'%' : '-' }}
                        </div>
                    </div>
                    <div class="text-meta text-text-dim">
                        {{ $eng['hits'] }} of {{ $eng['sample'] }} graded picks
                        @if($eng['sample'] < $minSample && $eng['sample'] > 0)
                            <span class="ml-1 text-amber">· small sample</span>
                        @endif
                    </div>
                </div>

                {{-- Row of three calibration tables --}}
                <div class="mt-5 grid md:grid-cols-3 gap-4">

                    {{-- By tier --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">
                            By Tier
                        </div>
                        <div class="space-y-1.5">
                            @foreach($tierOrder as $key)
                                @php $b = $tiers[$key] ?? ['rate' => null, 'sample' => 0]; @endphp
                                <div class="flex items-center gap-2">
                                    <span class="text-eyebrow uppercase tracking-widest w-14 font-semibold" style="color: {{ $tierColor[$key] }}">
                                        {{ strtoupper($key) }}
                                    </span>
                                    <div class="flex-1 h-1.5 rounded-full bg-slate-mid overflow-hidden">
                                        @if($b['rate'] !== null)
                                            <div class="h-full rounded-full" style="width: {{ max(2, min(100, $b['rate'] * 100)) }}%; background: {{ $tierColor[$key] }}"></div>
                                        @endif
                                    </div>
                                    <span class="font-mono text-mono-sm text-text w-16 text-right">
                                        @if($b['rate'] !== null)
                                            {{ number_format($b['rate'] * 100, 0) }}%
                                        @else
                                           ,
                                        @endif
                                    </span>
                                    <span class="font-mono text-nano text-text-dim w-8 text-right">{{ $b['sample'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- By Vegas heat --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">
                            By Vegas Heat
                        </div>
                        <div class="space-y-1.5">
                            @foreach($heatOrder as $key)
                                @php
                                    $b = $heat[$key] ?? ['rate' => null, 'sample' => 0];
                                    if ($key === 'unknown' && $b['sample'] === 0) continue;
                                @endphp
                                <div class="flex items-center gap-2">
                                    <span class="text-eyebrow uppercase tracking-widest w-14 font-semibold" style="color: {{ $heatColor[$key] }}">
                                        {{ strtoupper($key) }}
                                    </span>
                                    <div class="flex-1 h-1.5 rounded-full bg-slate-mid overflow-hidden">
                                        @if($b['rate'] !== null)
                                            <div class="h-full rounded-full" style="width: {{ max(2, min(100, $b['rate'] * 100)) }}%; background: {{ $heatColor[$key] }}"></div>
                                        @endif
                                    </div>
                                    <span class="font-mono text-mono-sm text-text w-16 text-right">
                                        @if($b['rate'] !== null)
                                            {{ number_format($b['rate'] * 100, 0) }}%
                                        @else
                                           ,
                                        @endif
                                    </span>
                                    <span class="font-mono text-nano text-text-dim w-8 text-right">{{ $b['sample'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>

                    {{-- By rank --}}
                    <div class="rounded-r10 border border-border-soft bg-slate-mid/30 p-3">
                        <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-2">
                            By Podium Rank
                        </div>
                        <div class="space-y-1.5">
                            @foreach($rankOrder as $key)
                                @php $b = $ranks[$key] ?? ['rate' => null, 'sample' => 0]; @endphp
                                <div class="flex items-center gap-2">
                                    <span class="font-mono text-mono-sm text-text w-14">#{{ $key }}</span>
                                    <div class="flex-1 h-1.5 rounded-full bg-slate-mid overflow-hidden">
                                        @if($b['rate'] !== null)
                                            <div class="h-full rounded-full bg-green" style="width: {{ max(2, min(100, $b['rate'] * 100)) }}%;"></div>
                                        @endif
                                    </div>
                                    <span class="font-mono text-mono-sm text-text w-16 text-right">
                                        @if($b['rate'] !== null)
                                            {{ number_format($b['rate'] * 100, 0) }}%
                                        @else
                                           ,
                                        @endif
                                    </span>
                                    <span class="font-mono text-nano text-text-dim w-8 text-right">{{ $b['sample'] }}</span>
                                </div>
                            @endforeach
                        </div>
                    </div>
                </div>

                {{-- Sample-size note --}}
                @if($eng['sample'] < $minSample)
                    <div class="mt-4 text-nano uppercase tracking-widest text-text-dim">
                        Buckets show, until at least {{ $minSample }} graded picks land. Snapshots start
                        after 23:30 ET nightly.
                    </div>
                @endif
            </section>
    </div>
</div>
