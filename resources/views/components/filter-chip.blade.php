@props([
    'active' => false,
    'as' => 'button',
])

@php
    $base = 'inline-flex items-center whitespace-nowrap px-3 py-1.5 rounded-full text-meta transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy';
    $state = $active
        ? 'bg-text text-canvas font-semibold border border-transparent'
        : 'bg-transparent text-text-mid border border-border-soft font-medium hover:text-text';
@endphp

@if($as === 'a')
    <a {{ $attributes->merge(['class' => "$base $state"]) }}>
        {{ $slot }}
    </a>
@else
    <button type="button" {{ $attributes->merge(['class' => "$base $state"]) }}>
        {{ $slot }}
    </button>
@endif
