@props([
    'range' => 60,           // int — time window in days, for eyebrow "HIT RATE · Nd"
    'overall' => null,       // ?float — 0..1 fractional hit rate, null if no data
    'delta' => null,         // ?float — percentage-point delta vs prior window
    'logged' => 0,           // int
    'decided' => 0,          // int
    'pending' => 0,          // int
    'showDelta' => true,     // bool — hide until hasEnoughData
])

@php
    $hasDelta = $showDelta && $delta !== null;
    $deltaUp  = $hasDelta ? ($delta >= 0) : false;
    $deltaSign = $deltaUp ? '+' : '';
@endphp

<section
    class="relative overflow-hidden bg-[#141928] border border-white/5 rounded-2xl p-6"
    aria-label="Overall hit rate"
>
    {{-- Ambient corner glow, top-right, 120x120 --}}
    <div
        aria-hidden="true"
        class="pointer-events-none absolute top-0 right-0"
        style="width:120px;height:120px;background:radial-gradient(circle at top right, rgba(0,255,135,0.08) 0%, transparent 70%);"
    ></div>

    {{-- Row 1: eyebrow + delta pill --}}
    <div class="relative flex items-start justify-between mb-1">
        <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#4D5568]">
            Hit Rate · {{ $range }}d
        </div>

        @if ($hasDelta)
            <div
                class="inline-flex items-center gap-1 px-[7px] py-[3px] rounded-full"
                style="background: {{ $deltaUp ? 'rgba(0,255,135,0.10)' : 'rgba(255,92,92,0.10)' }};"
                aria-label="Delta vs prior window: {{ $deltaSign }}{{ number_format($delta, 1) }} points"
            >
                @if ($deltaUp)
                    <svg width="8" height="8" viewBox="0 0 8 8" fill="none" aria-hidden="true">
                        <path d="M4 1L7 5H1L4 1Z" fill="#00FF87"/>
                    </svg>
                @else
                    <svg width="8" height="8" viewBox="0 0 8 8" fill="none" aria-hidden="true">
                        <path d="M4 7L1 3H7L4 7Z" fill="#FF5C5C"/>
                    </svg>
                @endif
                <span
                    class="font-mono text-[10px] leading-none"
                    style="color: {{ $deltaUp ? '#00FF87' : '#FF5C5C' }};"
                >{{ $deltaSign }}{{ number_format($delta, 1) }}</span>
            </div>
        @endif
    </div>

    {{-- Big number --}}
    <div class="relative flex items-baseline gap-1.5 mt-2">
        @if ($overall === null)
            <span
                class="font-mono text-[64px] md:text-[64px] text-[54px] leading-none text-[#4D5568]"
                style="letter-spacing: -0.04em;"
            >—</span>
        @else
            <span
                class="font-mono font-semibold text-[48px] md:text-[64px] leading-none text-[#00FF87]"
                style="letter-spacing: -0.04em;"
            >{{ number_format($overall * 100, 1) }}</span>
            <span class="text-[22px] font-medium text-[#00FF87]/50 leading-none">%</span>
        @endif
    </div>

    {{-- Divider row: Logged / Decided / Pending --}}
    <div class="relative flex items-stretch gap-6 mt-[14px] pt-[14px] border-t border-white/5">
        <div class="inline-flex flex-col">
            <div class="font-mono text-[15px] font-semibold leading-none text-[#F0F4FF]">
                {{ number_format($logged) }}
            </div>
            <div class="text-[10px] uppercase tracking-[0.08em] text-[#4D5568] mt-1.5">Logged</div>
        </div>
        <div class="w-px bg-white/5" aria-hidden="true"></div>
        <div class="inline-flex flex-col">
            <div class="font-mono text-[15px] font-semibold leading-none text-[#F0F4FF]">
                {{ number_format($decided) }}
            </div>
            <div class="text-[10px] uppercase tracking-[0.08em] text-[#4D5568] mt-1.5">Decided</div>
        </div>
        <div class="w-px bg-white/5" aria-hidden="true"></div>
        <div class="inline-flex flex-col">
            <div class="font-mono text-[15px] font-semibold leading-none text-[#FFB547]">
                {{ number_format($pending) }}
            </div>
            <div class="text-[10px] uppercase tracking-[0.08em] text-[#4D5568] mt-1.5">Pending</div>
        </div>
    </div>
</section>
