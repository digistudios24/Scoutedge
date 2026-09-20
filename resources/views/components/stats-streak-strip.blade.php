@props([
    'count' => 0,        // int — how many hits/misses in the current streak
    'type' => null,      // 'hit' | 'miss' | null
    'sport' => null,     // 'MLB' | 'NBA' | 'NFL' | null
])

@php
    // Normalize BackedEnum → string, uppercase for display.
    if ($sport instanceof \BackedEnum) {
        $sport = $sport->value;
    }
    $sport = $sport ? strtoupper((string) $sport) : null;

    $count = max(0, (int) $count);
    $isMiss = $type === 'miss';

    if ($type === null || $count === 0) {
        $copy = 'No streak yet — file a read.';
    } else {
        $noun   = $isMiss ? 'miss' : 'hit';
        $plural = $count === 1 ? $noun : ($isMiss ? 'misses' : 'hits');
        $copy   = "{$count} {$plural} in a row" . ($sport ? " · {$sport}" : '');
    }

    // 5-bar indicator caps at 5.
    $filled = min(5, $count);

    // Miss streaks tint red; the design's default is green.
    $barFill  = $isMiss ? '#FF5C5C' : '#00FF87';
    $barEmpty = '#252D42';
    $bgTint   = $isMiss ? 'rgba(255,92,92,0.04)' : 'rgba(0,255,135,0.04)';
    $borderTint = $isMiss ? 'rgba(255,92,92,0.15)' : 'rgba(0,255,135,0.15)';
    $eyebrowColor = $isMiss ? '#FF5C5C' : '#00FF87';
@endphp

<section
    class="flex justify-between items-center rounded-xl"
    style="padding: 16px 20px; background: {{ $bgTint }}; border: 1px solid {{ $borderTint }};"
    aria-label="Current streak"
>
    <div>
        <div class="text-[10px] font-semibold tracking-[0.14em] uppercase" style="color: {{ $eyebrowColor }};">
            Current Streak
        </div>
        <div class="text-[13px] text-[#B8C0D0] mt-1">{{ $copy }}</div>
    </div>

    <div class="flex" style="gap: 4px;" aria-hidden="true">
        @for ($i = 0; $i < 5; $i++)
            <div
                style="width: 10px; height: 22px; border-radius: 2px;
                       background: {{ $i < $filled ? $barFill : $barEmpty }};"
            ></div>
        @endfor
    </div>
</section>
