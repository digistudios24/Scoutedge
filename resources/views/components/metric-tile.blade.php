@props([
    'value' => '',       // stat value shown large (mono)
    'label' => '',       // small uppercase label below
    'color' => 'text',   // token key for value color: text, amber, green, watch, text-mid, red
])

@php
    $valueColorMap = [
        'text'     => 'text-text',
        'text-mid' => 'text-text-mid',
        'amber'    => 'text-amber',
        'green'    => 'text-green',
        'watch'    => 'text-watch',
        'red'      => 'text-red',
    ];
    $valCls = $valueColorMap[$color] ?? 'text-text';
@endphp

<div {{ $attributes->merge(['class' => 'inline-flex flex-col']) }}>
    <div class="font-mono text-mono-lg leading-none {{ $valCls }}">
        {{ $value ?? '' }}
    </div>
    <div class="text-nano uppercase text-text-dim mt-1">
        {{ $label ?? '' }}
    </div>
</div>
