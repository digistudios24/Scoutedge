@props([
    'type' => null, // 'gold' | 'silver' | 'bronze' | null
])

@php
    $t = is_string($type) ? strtolower($type) : null;
    $map = [
        'gold'   => ['fill' => '#FFB547', 'stroke' => '#8A5A00', 'label' => 'GOLD'],
        'silver' => ['fill' => '#C0C6D0', 'stroke' => '#5C6273', 'label' => 'SILVER'],
        'bronze' => ['fill' => '#CD7F32', 'stroke' => '#6A3E15', 'label' => 'BRONZE'],
    ];
    $cfg = $map[$t] ?? null;
@endphp

@if($cfg)
    <span
        {{ $attributes->merge([
            'class' => 'inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7 border bg-slate-mid/70',
            'aria-label' => $cfg['label'] . ' pick',
            'title' => $cfg['label'] . ' pick',
        ]) }}
        style="border-color: {{ $cfg['stroke'] }}55;"
    >
        {{-- Circle medal SVG. Purely decorative; label text carries semantics. --}}
        <svg viewBox="0 0 16 16" width="12" height="12" aria-hidden="true">
            <circle cx="8" cy="9" r="5" fill="{{ $cfg['fill'] }}" stroke="{{ $cfg['stroke'] }}" stroke-width="1"/>
            <path d="M5 1 L8 6 L11 1" fill="none" stroke="{{ $cfg['stroke'] }}" stroke-width="1.2"/>
            <text x="8" y="11.2" text-anchor="middle" font-family="monospace" font-size="5" fill="{{ $cfg['stroke'] }}" font-weight="bold">
                {{ substr($cfg['label'], 0, 1) }}
            </text>
        </svg>
        <span class="text-nano uppercase tracking-widest font-semibold" style="color: {{ $cfg['fill'] }};">
            {{ $cfg['label'] }}
        </span>
    </span>
@endif
