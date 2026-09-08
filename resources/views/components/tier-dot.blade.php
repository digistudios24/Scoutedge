@props([
    'tier' => 'high',        // high | medium | watch
    'glow' => false,          // adds shadow-glow-high only on tier=high
    'size' => 6,              // px diameter
    'srLabel' => true,        // include screen-reader-only label text
])

@php
    // Accept either the string ("high") or the ConfidenceTier enum instance
    // from callers; both resolve to a string key here.
    $tierKey = $tier instanceof \App\Enums\ConfidenceTier
        ? $tier->value
        : (string) $tier;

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
    $bg = $bgMap[$tierKey] ?? $bgMap['high'];
    $glowCls = ($glow && $tierKey === 'high') ? 'shadow-glow-high' : '';
    $style = "width: {$size}px; height: {$size}px;";
@endphp

<span
    {{ $attributes->merge(['class' => "inline-block rounded-full $bg $glowCls"]) }}
    style="{{ $style }}"
    aria-hidden="true"
></span>
@if($srLabel)
    <span class="sr-only">{{ $labelMap[$tierKey] ?? 'Confidence' }}</span>
@endif
