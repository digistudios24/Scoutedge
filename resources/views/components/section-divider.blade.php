@props([
    'color' => 'border',   // border | amber
    'pulse' => false,       // amber pulsing dot before the label
])

@php
    $isAmber = $color === 'amber';
    $labelCls = $isAmber ? 'text-amber' : 'text-text-dim';
    $lineCls  = $isAmber ? 'bg-amber/15' : 'bg-border';
@endphp

<div {{ $attributes->merge(['class' => 'flex items-center gap-2']) }}>
    @if($pulse)
        <span
            class="inline-block rounded-full bg-amber animate-pulse-dot motion-reduce:animate-none"
            style="width: 6px; height: 6px;"
            aria-hidden="true"
        ></span>
    @endif
    @if(trim($slot))
        <div class="text-eyebrow uppercase {{ $labelCls }}">{{ $slot }}</div>
    @endif
    <div class="flex-1 h-px {{ $lineCls }}"></div>
</div>
