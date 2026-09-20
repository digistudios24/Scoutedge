@props([
    'points' => [],           // array of ?float (0..1) — null = break in line
    'labels' => [],           // array of ?string — leftmost/mid/rightmost only rendered
    'label' => 'Trend',       // eyebrow text
    'meta' => '7-day rolling', // right-aligned mono meta
    'emptyState' => false,    // when true, render placeholder copy instead of SVG
    'emptyCopy' => 'Data building.',
])

@php
    // ---------------------------------------------------------------
    // Build sparkline segments. Breaks on nulls so we don't lie about
    // missing days by connecting a straight line across them.
    // Viewbox is 320x70 with 5px vertical padding (line lives in 5..65).
    // ---------------------------------------------------------------
    $paths = [];
    $areas = [];
    $endX = null;
    $endY = null;

    $count = count($points);
    if (! $emptyState && $count > 0) {
        $xFor = function (int $i) use ($count) {
            if ($count === 1) {
                return 160.0;
            }
            return round(($i / ($count - 1)) * 320, 2);
        };
        $yFor = fn (float $rate) => round(65 - ($rate * 60), 2);

        $segment = [];
        $flush = function () use (&$segment, &$paths, &$areas) {
            if (count($segment) < 2) {
                $segment = [];
                return;
            }
            $d = 'M' . $segment[0][0] . ',' . $segment[0][1];
            for ($k = 1; $k < count($segment); $k++) {
                $d .= ' L' . $segment[$k][0] . ',' . $segment[$k][1];
            }
            $paths[] = $d;

            $area = $d
                . ' L' . $segment[count($segment) - 1][0] . ',70'
                . ' L' . $segment[0][0] . ',70 Z';
            $areas[] = $area;

            $segment = [];
        };

        foreach ($points as $i => $rate) {
            if ($rate === null) {
                $flush();
                continue;
            }
            $x = $xFor((int) $i);
            $y = $yFor((float) $rate);
            $segment[] = [$x, $y];
            $endX = $x;
            $endY = $y;
        }
        $flush();
    }

    // Unique id so multiple sparklines can coexist without gradient collisions.
    $gradId = 'sparkGrad-' . substr(md5(uniqid('', true)), 0, 6);
@endphp

<section
    class="bg-[#141928] border border-white/5 rounded-xl"
    style="padding: 18px 20px;"
    aria-label="{{ $label }}"
>
    <div class="flex items-center justify-between mb-[14px]">
        <div class="text-[10px] font-semibold tracking-[0.14em] uppercase text-[#4D5568]">{{ $label }}</div>
        <span class="font-mono text-[10px] text-[#6B7A99]">{{ $meta }}</span>
    </div>

    @if ($emptyState)
        <div class="py-6 text-center">
            <p class="text-[13px] text-[#8892A4]">{{ $emptyCopy }}</p>
        </div>
    @else
        <svg
            viewBox="0 0 320 70"
            class="w-full h-[70px]"
            preserveAspectRatio="none"
            role="img"
            aria-label="Sparkline of rolling hit rate"
        >
            <defs>
                <linearGradient id="{{ $gradId }}" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="#00FF87" stop-opacity="0.30"/>
                    <stop offset="100%" stop-color="#00FF87" stop-opacity="0"/>
                </linearGradient>
            </defs>

            {{-- Baseline (dashed midline) --}}
            <line x1="0" y1="35" x2="320" y2="35"
                  stroke="#252D42" stroke-width="1" stroke-dasharray="2,3"/>

            {{-- Areas first so line rides on top --}}
            @foreach ($areas as $area)
                <path d="{{ $area }}" fill="url(#{{ $gradId }})"/>
            @endforeach

            {{-- Line segments --}}
            @foreach ($paths as $d)
                <path d="{{ $d }}"
                      stroke="#00FF87" stroke-width="1.5" fill="none"
                      stroke-linecap="round" stroke-linejoin="round"/>
            @endforeach

            {{-- End marker: 3px filled dot + 6px stroke ring --}}
            @if ($endX !== null)
                <circle cx="{{ $endX }}" cy="{{ $endY }}" r="3" fill="#00FF87"/>
                <circle cx="{{ $endX }}" cy="{{ $endY }}" r="6"
                        fill="none" stroke="#00FF87" stroke-opacity="0.35" stroke-width="1">
                    <animate attributeName="stroke-opacity"
                             values="0.35;0.05;0.35" dur="2s" repeatCount="indefinite"/>
                </circle>
            @endif
        </svg>

        @if (! empty($labels))
            @php
                $labelCount = count($labels);
                $first = $labels[0] ?? null;
                $mid   = $labels[(int) floor(($labelCount - 1) / 2)] ?? null;
                $last  = $labels[$labelCount - 1] ?? null;
            @endphp
            <div class="flex justify-between mt-1.5 font-mono text-[9px] text-[#4D5568]">
                <span>{{ $first }}</span>
                <span>{{ $mid }}</span>
                <span>{{ $last }}</span>
            </div>
        @endif
    @endif
</section>
