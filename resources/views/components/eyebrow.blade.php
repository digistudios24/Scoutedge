@props(['color' => 'dim'])

@php
    $map = [
        'dim'   => 'text-text-dim',
        'green' => 'text-green',
        'amber' => 'text-amber',
        'slate' => 'text-watch',
    ];
    $cls = $map[$color] ?? $map['dim'];
@endphp

<div {{ $attributes->merge(['class' => "text-eyebrow uppercase $cls"]) }}>
    {{ $slot }}
</div>
