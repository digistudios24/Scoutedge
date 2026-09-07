@props([
    'tier' => 'high',        // high | medium | watch
    'glow' => false,          // adds shadow-glow-high only on tier=high
    'size' => 6,              // px diameter
    'srLabel' => true,        // include screen-reader-only label text
])

@php
    $bgMap = [
        'high'   => 'bg-green',
        'medium' => 'bg-amber',
        'watch'  => 'bg-watch',
    ];
    $labelMap = [
        'high'   => 'High confidence',
        'medium' => 'Medium confidence',
        'watch'  => 'Watch',
    ];
    $bg = $bgMap[$tier] ?? $bgMap['high'];
    $glowCls = ($glow && $tier === 'high') ? 'shadow-glow-high' : '';
    $style = "width: {$size}px; height: {$size}px;";
@endphp

<span
    {{ $attributes->merge(['class' => "inline-block rounded-full $bg $glowCls"]) }}
    style="{{ $style }}"
    aria-hidden="true"
></span>
@if($srLabel)
    <span class="sr-only">{{ $labelMap[$tier] ?? 'Confidence' }}</span>
@endif
