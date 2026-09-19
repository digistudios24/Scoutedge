@php
    use Illuminate\Support\Carbon;

    // --- Snapshot every computed once so the view reads consistent -----
    // per-render values (and so we don't re-invoke the FlagService for
    // the same value across multiple usages in the same template).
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

    // --- Helper: format a fractional rate (0..1) as "27.4%" or "—". ----
    $fmtRate = function (?float $r, int $decimals = 0): string {
        if ($r === null) {
            return '—';
        }
        return number_format($r * 100, $decimals) . '%';
    };

    // --- Sparkline path construction. Splits into segments across null
    // rate points so the line breaks rather than lying about missing
    // days. Viewbox is 320x70 with 5px top/bottom padding.
    $sparkPaths   = [];
    $sparkAreas   = [];
    $sparkEndX    = null;
    $sparkEndY    = null;

    $trendCount = count($trend);
    if ($trendCount > 0) {
        $xFor = function (int $i) use ($trendCount) {
            if ($trendCount === 1) {
                return 160.0;
            }
            return round(($i / ($trendCount - 1)) * 320, 2);
        };
        $yFor = fn (float $rate) => round(70 - ($rate * 60) - 5, 2);

        $segment = [];
        $flush = function () use (&$segment, &$sparkPaths, &$sparkAreas) {
            if (count($segment) < 2) {
                // Single-point segments render only as end marker; skip
                // the path/area to keep the SVG clean.
                $segment = [];
                return;
            }
            $d = 'M' . $segment[0][0] . ',' . $segment[0][1];
            for ($k = 1; $k < count($segment); $k++) {
                $d .= ' L' . $segment[$k][0] . ',' . $segment[$k][1];
            }
            $sparkPaths[] = $d;

            // Area = same line, then down to y=70 on both ends.
            $area = $d
                . ' L' . $segment[count($segment) - 1][0] . ',70'
                . ' L' . $segment[0][0] . ',70 Z';
            $sparkAreas[] = $area;

            $segment = [];
        };

        foreach ($trend as $i => $point) {
            if ($point['rate'] === null) {
                $flush();
                continue;
            }
            $x = $xFor($i);
            $y = $yFor((float) $point['rate']);
            $segment[] = [$x, $y];
            $sparkEndX = $x;
            $sparkEndY = $y;
        }
        $flush();
    }

    // --- X-axis labels: first / middle / last non-empty date. ----------
    $firstDate = $trendCount > 0 ? $trend[0]['date'] : null;
    $midDate   = $trendCount > 0 ? $trend[(int) floor(($trendCount - 1) / 2)]['date'] : null;
    $lastDate  = $trendCount > 0 ? $trend[$trendCount - 1]['date'] : null;

    // --- Streak strip copy. ---
    $streakCount = (int) ($streak['count'] ?? 0);
    $streakType  = $streak['type'] ?? null; // 'hit' | 'miss' | null
    $streakSportRaw = $streak['sport'] ?? null;
    // BackedEnum → its string value; anything else falls through unchanged.
    $streakSport = $streakSportRaw instanceof \BackedEnum ? $streakSportRaw->value : $streakSportRaw;

    if ($streakType === null || $streakCount === 0) {
        $streakText = 'No streak yet — file a read.';
    } else {
        $noun = $streakType === 'hit' ? 'hit' : 'miss';
        $plural = $streakCount === 1 ? $noun : ($noun === 'miss' ? 'misses' : 'hits');
        $streakText = "{$streakCount} {$plural} in a row"
            . ($streakSport ? ' · ' . strtoupper($streakSport) : '');
    }

    // Capped fill for the 5-bar indicator.
    $barsFilled = max(0, min(5, $streakCount));

    // --- By Sport / By Window helpers. ---
    $sportRows = [
        ['label' => 'MLB', 'rate' => $bySport['MLB'] ?? null],
        ['label' => 'NBA', 'rate' => $bySport['NBA'] ?? null],
        ['label' => 'NFL', 'rate' => $bySport['NFL'] ?? null],
    ];
    // SSOT amended 2026-09-11: only 1-day and 2-day windows exist.
    $windowRows = [
        ['label' => '1 day', 'rate' => $byWindow[1] ?? null],
        ['label' => '2 days', 'rate' => $byWindow[2] ?? null],
    ];

    // ---- New: observation-type rows for Panel A. ---------------------
    $obsRows = [
        [
            'key'   => 'both',
            'label' => 'Both (data + eye test)',
            'tier'  => 'high',
            'bar'   => 'bg-green',
            'valueColor' => 'green',
        ],
        [
            'key'   => 'eye_test_only',
            'label' => 'Eye test only',
            'tier'  => 'medium',
            'bar'   => 'bg-amber',
            'valueColor' => 'text',
        ],
        [
            'key'   => 'data_backed',
            'label' => 'Data-backed only',
            'tier'  => 'watch',
            'bar'   => 'bg-watch',
            'valueColor' => 'text-mid',
        ],
    ];

    // ---- New: day-lag rows for Panel C. -------------------------------
    $lagRows = [
        ['key' => '0d',  'label' => '0 days',  'rate' => $byDayLag['0d']  ?? null],
        ['key' => '1d',  'label' => '1 day',   'rate' => $byDayLag['1d']  ?? null],
        ['key' => '2d+', 'label' => '2+ days', 'rate' => $byDayLag['2d+'] ?? null],
    ];

    // Confidence tiers in display order (SSOT tier ordering).
    $confidenceRows = [
        ['key' => 'high',   'label' => 'High',   'tier' => 'high',   'bar' => 'bg-green', 'valueColor' => 'green'],
        ['key' => 'medium', 'label' => 'Medium', 'tier' => 'medium', 'bar' => 'bg-amber', 'valueColor' => 'text'],
        ['key' => 'watch',  'label' => 'Watch',  'tier' => 'watch',  'bar' => 'bg-watch', 'valueColor' => 'text-mid'],
    ];
@endphp

<div>
    {{-- =============================================================
         Header slot — eyebrow + title + 30/60/90 segmented control
         ============================================================= --}}
    <x-slot name="header">
        <div class="flex items-center justify-between gap-4">
            <div>
                <x-eyebrow color="green">Performance</x-eyebrow>
                <h1 class="text-title text-text mt-1">The record.</h1>
            </div>

            <div
                role="tablist"
                aria-label="Time range"
                class="inline-flex gap-0.5 p-[3px] bg-slate border border-border rounded-r8"
            >
                @foreach ([30, 60, 90] as $option)
                    @php $isActive = $range === $option; @endphp
                    <button
                        type="button"
                        role="tab"
                        aria-selected="{{ $isActive ? 'true' : 'false' }}"
                        wire:click="setRange({{ $option }})"
                        class="px-[10px] py-[6px] rounded-[5px] text-micro font-semibold transition-colors
                               {{ $isActive ? 'bg-slate-mid text-text' : 'bg-transparent text-text-dim hover:text-text-mid' }}"
                    >
                        {{ $option }}d
                    </button>
                @endforeach
            </div>
        </div>
    </x-slot>

    {{-- ============ Screen body — mobile-first, 24px gutters ========= --}}
    <div class="px-6 pt-5 pb-8 space-y-5">

        {{-- ------------------------------------------------------------
             Headline hit-rate card
             ------------------------------------------------------------ --}}
        <section
            class="relative overflow-hidden bg-slate border border-border rounded-r14 p-6"
            aria-label="Overall hit rate"
        >
            {{-- Ambient glow, top-right --}}
            <div
                aria-hidden="true"
                class="pointer-events-none absolute top-0 right-0"
                style="width:120px;height:120px;background:radial-gradient(circle, rgba(0,255,135,0.08) 0%, transparent 70%);"
            ></div>

            {{-- Row 1: eyebrow + delta pill --}}
            <div class="flex items-start justify-between mb-1">
                <x-eyebrow>Hit Rate · {{ $range }}d</x-eyebrow>

                @if ($enough && $delta !== null)
                    @php
                        $up = $delta >= 0;
                        $sign = $up ? '+' : '';
                    @endphp
                    <div class="inline-flex items-center gap-1 px-[7px] py-[3px] bg-green/10 rounded-r7"
                         aria-label="Delta vs prior window: {{ $sign }}{{ number_format($delta, 1) }} points">
                        @if ($up)
                            <svg width="8" height="8" viewBox="0 0 8 8" fill="none" aria-hidden="true">
                                <path d="M4 1L7 5H1L4 1Z" fill="#00FF87"/>
                            </svg>
                        @else
                            <svg width="8" height="8" viewBox="0 0 8 8" fill="none" aria-hidden="true">
                                <path d="M4 7L1 3H7L4 7Z" fill="#FF5C5C"/>
                            </svg>
                        @endif
                        <x-mono-number size="xs" :color="$up ? 'green' : 'red'">
                            {{ $sign }}{{ number_format($delta, 1) }}
                        </x-mono-number>
                    </div>
                @endif
            </div>

            {{-- Big number --}}
            <div class="flex items-baseline gap-1.5 mt-2">
                @if ($overall === null)
                    <span class="font-mono text-mono-hero text-text-dim leading-none">—</span>
                @else
                    <x-mono-number size="hero" color="green" class="leading-none">
                        {{ number_format($overall * 100, 1) }}
                    </x-mono-number>
                    <span class="text-[22px] font-medium text-green opacity-50">%</span>
                @endif
            </div>

            {{-- Divider row: Logged / Decided / Pending.
                 Inlined rather than using <x-metric-tile>: that shared
                 component's slot API for value/label isn't wired up
                 (touching it is Chloe's call, not mine). --}}
            <div class="flex items-stretch gap-4 mt-[14px] pt-[14px] border-t border-border">
                <div class="inline-flex flex-col">
                    <div class="font-mono text-mono-lg leading-none text-text">
                        {{ number_format($totals['logged']) }}
                    </div>
                    <div class="text-nano uppercase text-text-dim mt-1">Logged</div>
                </div>
                <div class="w-px bg-border" aria-hidden="true"></div>
                <div class="inline-flex flex-col">
                    <div class="font-mono text-mono-lg leading-none text-text">
                        {{ number_format($totals['decided']) }}
                    </div>
                    <div class="text-nano uppercase text-text-dim mt-1">Decided</div>
                </div>
                <div class="w-px bg-border" aria-hidden="true"></div>
                <div class="inline-flex flex-col">
                    <div class="font-mono text-mono-lg leading-none text-amber">
                        {{ number_format($totals['pending']) }}
                    </div>
                    <div class="text-nano uppercase text-text-dim mt-1">Pending</div>
                </div>
            </div>
        </section>

        {{-- ------------------------------------------------------------
             Trend sparkline (or early-data placeholder)
             ------------------------------------------------------------ --}}
        <section
            class="bg-slate border border-border rounded-r12"
            style="padding:18px 20px;"
            aria-label="Rolling 7-day hit rate trend"
        >
            <div class="flex items-center justify-between mb-[14px]">
                <x-eyebrow>Trend</x-eyebrow>
                <span class="font-mono text-mono-xs text-watch">7-day rolling</span>
            </div>

            @if (! $enough)
                <div class="py-6 text-center">
                    <p class="text-body text-text-mid">
                        Data building — {{ (int) $totals['decided'] }} of 10 flags decided.
                    </p>
                </div>
            @else
                <svg viewBox="0 0 320 70" class="w-full h-[70px]" role="img" aria-label="Sparkline of rolling 7-day hit rate">
                    <defs>
                        <linearGradient id="sparkGrad" x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stop-color="#00FF87" stop-opacity="0.3"/>
                            <stop offset="100%" stop-color="#00FF87" stop-opacity="0"/>
                        </linearGradient>
                    </defs>

                    {{-- Baseline (dashed) --}}
                    <line x1="0" y1="35" x2="320" y2="35"
                          stroke="#252D42" stroke-width="1" stroke-dasharray="2,3"/>

                    {{-- Area fills (drawn first so line sits on top) --}}
                    @foreach ($sparkAreas as $area)
                        <path d="{{ $area }}" fill="url(#sparkGrad)"/>
                    @endforeach

                    {{-- Line segments --}}
                    @foreach ($sparkPaths as $d)
                        <path d="{{ $d }}"
                              stroke="#00FF87" stroke-width="1.5" fill="none"
                              stroke-linecap="round" stroke-linejoin="round"/>
                    @endforeach

                    {{-- End marker: filled dot + pulsing ring --}}
                    @if ($sparkEndX !== null)
                        <circle cx="{{ $sparkEndX }}" cy="{{ $sparkEndY }}" r="3" fill="#00FF87"/>
                        <circle cx="{{ $sparkEndX }}" cy="{{ $sparkEndY }}" r="6"
                                fill="none" stroke="#00FF87" stroke-opacity="0.3" stroke-width="1"
                                class="animate-pulse-ring" style="transform-origin: {{ $sparkEndX }}px {{ $sparkEndY }}px;"/>
                    @endif
                </svg>

                <div class="flex justify-between mt-1.5 font-mono text-mono-nano text-text-dim">
                    <span>{{ $firstDate ? Carbon::parse($firstDate)->isoFormat('MMM D') : '' }}</span>
                    <span>{{ $midDate ? Carbon::parse($midDate)->isoFormat('MMM D') : '' }}</span>
                    <span>{{ $lastDate ? Carbon::parse($lastDate)->isoFormat('MMM D') : '' }}</span>
                </div>
            @endif
        </section>

        {{-- ------------------------------------------------------------
             By Confidence table
             ------------------------------------------------------------ --}}
        <section aria-label="Hit rate by confidence tier">
            <div class="mb-3">
                <x-eyebrow>By Confidence</x-eyebrow>
            </div>

            <div class="bg-slate border border-border rounded-r12 overflow-hidden">
                @foreach ($confidenceRows as $i => $row)
                    @php
                        $rate = $byConfidence[$row['key']] ?? null;
                        $pct  = $rate === null ? 0 : max(0, min(100, $rate * 100));
                    @endphp
                    <div class="grid items-center gap-3"
                         style="grid-template-columns: 90px 1fr 60px; padding: 14px 18px;
                                {{ $i < count($confidenceRows) - 1 ? 'border-bottom: 1px solid rgba(255,255,255,0.05);' : '' }}">

                        <div class="flex items-center gap-2">
                            <x-tier-dot :tier="$row['tier']" :srLabel="false" />
                            <span class="text-meta font-medium text-text">{{ $row['label'] }}</span>
                        </div>

                        <div class="h-1 bg-slate-edge rounded-full overflow-hidden">
                            <div class="h-full {{ $row['bar'] }} rounded-full transition-all duration-500"
                                 style="width: {{ number_format($pct, 2, '.', '') }}%;"></div>
                        </div>

                        <div class="text-right">
                            @if ($rate === null)
                                <span class="font-mono text-mono-md text-text-dim">—</span>
                            @else
                                <x-mono-number size="md" :color="$row['valueColor']">
                                    {{ number_format($rate * 100, 0) }}%
                                </x-mono-number>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ------------------------------------------------------------
             Panel A — Hit rate by observation type
             ------------------------------------------------------------ --}}
        <section aria-label="Hit rate by observation type">
            <div class="mb-3">
                <x-eyebrow>By Observation</x-eyebrow>
            </div>

            <div class="bg-slate border border-border rounded-r12 overflow-hidden">
                @foreach ($obsRows as $i => $row)
                    @php
                        $rate = $byObsType[$row['key']] ?? null;
                        $pct  = $rate === null ? 0 : max(0, min(100, $rate * 100));
                    @endphp
                    <div class="grid items-center gap-3"
                         style="grid-template-columns: 180px 1fr 60px; padding: 14px 18px;
                                {{ $i < count($obsRows) - 1 ? 'border-bottom: 1px solid rgba(255,255,255,0.05);' : '' }}">

                        <div class="flex items-center gap-2">
                            <x-tier-dot :tier="$row['tier']" :srLabel="false" />
                            <span class="text-meta font-medium text-text">{{ $row['label'] }}</span>
                        </div>

                        <div class="h-1 bg-slate-edge rounded-full overflow-hidden">
                            <div class="h-full {{ $row['bar'] }} rounded-full transition-all duration-500"
                                 style="width: {{ number_format($pct, 2, '.', '') }}%;"></div>
                        </div>

                        <div class="text-right">
                            @if ($rate === null)
                                <span class="font-mono text-mono-md text-text-dim">—</span>
                            @else
                                <x-mono-number size="md" :color="$row['valueColor']">
                                    {{ number_format($rate * 100, 0) }}%
                                </x-mono-number>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

        {{-- ------------------------------------------------------------
             Panel B — Closing-line value strip
             ------------------------------------------------------------ --}}
        <section
            class="flex justify-between items-center rounded-r12 bg-green/[0.04] border border-green/15"
            style="padding: 16px 20px;"
            aria-label="Average closing-line value"
        >
            <div>
                <x-eyebrow color="green">Closing Line Value</x-eyebrow>
                <div class="text-[13px] text-text-strong mt-1">
                    Avg delta vs closing line · {{ $range }}-day range
                </div>
                <div class="text-nano text-text-dim mt-0.5">Positive = you beat the market</div>
            </div>

            <div class="text-right">
                @if ($avgClv === null)
                    <span class="font-mono text-mono-xl text-text-dim">—</span>
                @else
                    @php
                        $clvPositive = $avgClv >= 0;
                        $clvSign = $clvPositive ? '+' : '';
                        // Whole American-odds points read cleaner than 2 decimals here.
                        $clvDisplay = $clvSign . number_format($avgClv, 0);
                    @endphp
                    <x-mono-number
                        size="xl"
                        :color="$clvPositive ? 'green' : 'red'"
                        aria-label="Average closing-line-value delta: {{ $clvDisplay }} American-odds points"
                    >
                        {{ $clvDisplay }}
                    </x-mono-number>
                @endif
            </div>
        </section>

        {{-- ------------------------------------------------------------
             Split grid: By Sport | By Window | By Day Lag
             (2-col on mobile, 3-col from md up)
             ------------------------------------------------------------ --}}
        <section class="grid grid-cols-2 md:grid-cols-3 gap-2.5" aria-label="Hit rate splits">
            {{-- By Sport --}}
            <div class="bg-slate border border-border rounded-r12 p-[14px]">
                <div class="mb-3"><x-eyebrow>By Sport</x-eyebrow></div>
                <div class="flex flex-col gap-2.5">
                    @foreach ($sportRows as $row)
                        <div class="flex justify-between items-baseline">
                            <span class="text-[11px] tracking-[0.04em]
                                {{ $row['rate'] === null ? 'text-text-dim' : 'text-text-mid' }}">
                                {{ $row['label'] }}
                            </span>
                            @if ($row['rate'] === null)
                                <span class="font-mono text-[13px] text-text-dim">—</span>
                            @else
                                @php
                                    // Best sport row (first non-null with highest rate) => green.
                                    $isBest = $row['rate'] === max(array_filter(array_column($sportRows, 'rate'), fn ($v) => $v !== null));
                                @endphp
                                <x-mono-number size="base" :color="$isBest ? 'green' : 'text'">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </x-mono-number>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- By Window --}}
            <div class="bg-slate border border-border rounded-r12 p-[14px]">
                <div class="mb-3"><x-eyebrow>By Window</x-eyebrow></div>
                <div class="flex flex-col gap-2.5">
                    @foreach ($windowRows as $row)
                        <div class="flex justify-between items-baseline">
                            <span class="text-[11px] tracking-[0.04em]
                                {{ $row['rate'] === null ? 'text-text-dim' : 'text-text-mid' }}">
                                {{ $row['label'] }}
                            </span>
                            @if ($row['rate'] === null)
                                <span class="font-mono text-[13px] text-text-dim">—</span>
                            @else
                                @php
                                    $isBest = $row['rate'] === max(array_filter(array_column($windowRows, 'rate'), fn ($v) => $v !== null));
                                @endphp
                                <x-mono-number size="base" :color="$isBest ? 'green' : 'text'">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </x-mono-number>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- By Day Lag --}}
            <div class="bg-slate border border-border rounded-r12 p-[14px]">
                <div class="mb-3"><x-eyebrow>By Day Lag</x-eyebrow></div>
                <div class="flex flex-col gap-2.5">
                    @foreach ($lagRows as $row)
                        <div class="flex justify-between items-baseline">
                            <span class="text-[11px] tracking-[0.04em]
                                {{ $row['rate'] === null ? 'text-text-dim' : 'text-text-mid' }}">
                                {{ $row['label'] }}
                            </span>
                            @if ($row['rate'] === null)
                                <span class="font-mono text-[13px] text-text-dim">—</span>
                            @else
                                @php
                                    // Green when the bucket is meeting/beating the 50% benchmark.
                                    $isStrong = $row['rate'] >= 0.5;
                                @endphp
                                <x-mono-number size="base" :color="$isStrong ? 'green' : 'text'">
                                    {{ number_format($row['rate'] * 100, 0) }}%
                                </x-mono-number>
                            @endif
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- ------------------------------------------------------------
             Streak strip
             ------------------------------------------------------------ --}}
        <section
            class="flex justify-between items-center rounded-r12 bg-green/[0.04] border border-green/15"
            style="padding: 16px 20px;"
            aria-label="Current streak"
        >
            <div>
                <x-eyebrow color="green">Current Streak</x-eyebrow>
                <div class="text-body text-text-strong mt-1">{{ $streakText }}</div>
            </div>

            <div class="flex gap-1" aria-hidden="true">
                @for ($i = 0; $i < 5; $i++)
                    <div
                        class="rounded-[2px]
                            {{ $i < $barsFilled
                                ? ($streakType === 'miss' ? 'bg-red' : 'bg-green')
                                : 'bg-slate-edge' }}"
                        style="width: 10px; height: 22px;"
                    ></div>
                @endfor
            </div>
        </section>

    </div>
</div>
