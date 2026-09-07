@props([
    'size' => 'base',   // nano | xs | sm | base | md | lg | xl | 2xl | hero
    'color' => 'text',  // text, text-mid, text-dim, green, amber, red, watch
])

@php
    $sizeMap = [
        'nano' => 'text-mono-nano',
        'xs'   => 'text-mono-xs',
        'sm'   => 'text-mono-sm',
        'base' => 'text-mono-base',
        'md'   => 'text-mono-md',
        'lg'   => 'text-mono-lg',
        'xl'   => 'text-mono-xl',
        '2xl'  => 'text-mono-2xl',
        'hero' => 'text-mono-hero',
    ];
    $colorMap = [
        'text'     => 'text-text',
        'text-mid' => 'text-text-mid',
        'text-dim' => 'text-text-dim',
        'green'    => 'text-green',
        'amber'    => 'text-amber',
        'red'      => 'text-red',
        'watch'    => 'text-watch',
    ];
    $sizeCls  = $sizeMap[$size] ?? $sizeMap['base'];
    $colorCls = $colorMap[$color] ?? $colorMap['text'];
@endphp

<span {{ $attributes->merge(['class' => "font-mono $sizeCls $colorCls"]) }}>{{ $slot }}</span>
