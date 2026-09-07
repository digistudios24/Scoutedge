@props(['verdict' => null])   {{-- hit | miss | expired --}}

@php
    $map = [
        'hit' => [
            'label' => 'Hit',
            'text'  => 'text-green',
            'bg'    => 'bg-green/10',
            'ring'  => 'border-green/30',
        ],
        'miss' => [
            'label' => 'Miss',
            'text'  => 'text-red',
            'bg'    => 'bg-red/10',
            'ring'  => 'border-red/25',
        ],
        'expired' => [
            'label' => 'Expired',
            'text'  => 'text-amber',
            'bg'    => 'bg-amber/10',
            'ring'  => 'border-amber/25',
        ],
    ];
    $v = $map[$verdict] ?? null;
@endphp

@if($v)
    <span
        class="inline-flex items-center px-2 py-1 rounded-r8 border text-nano uppercase font-semibold {{ $v['text'] }} {{ $v['bg'] }} {{ $v['ring'] }}"
    >
        {{ $v['label'] }}
    </span>
@endif
