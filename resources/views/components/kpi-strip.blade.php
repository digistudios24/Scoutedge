{{--
    KPI strip — 4-tile row surfacing top-level numbers.

    Prop: :tiles => array of associative arrays with:
        - label (string)         required
        - value (string|int|null) required — null renders as em-dash
        - tone  (green|amber|red|neutral) optional, defaults to neutral
        - delta (string|null)    optional caption under the number

    Hidden on mobile — the mobile header already surfaces the primary
    numeric so we don't double-render.
--}}
@props(['tiles' => []])

@php
    $tiles = is_array($tiles) ? array_slice($tiles, 0, 4) : [];

    // Tone → per-tile styling. Kept as static maps so Tailwind's JIT can
    // see every class it needs to generate.
    $borderTone = [
        'green'   => 'text-green',
        'amber'   => 'text-amber',
        'red'     => 'text-red',
        'neutral' => 'text-text',
    ];
    $dotTone = [
        'green'   => 'bg-green',
        'amber'   => 'bg-amber',
        'red'     => 'bg-red',
        'neutral' => 'bg-text-dim',
    ];
    $glowStyle = [
        'green'   => 'background: radial-gradient(circle at 50% 100%, rgba(0,255,135,0.10), transparent 60%);',
        'amber'   => 'background: radial-gradient(circle at 50% 100%, rgba(255,181,71,0.10), transparent 60%);',
        'red'     => 'background: radial-gradient(circle at 50% 100%, rgba(255,92,92,0.10), transparent 60%);',
        'neutral' => '',
    ];
    $valueGlow = [
        'green'   => 'text-green [text-shadow:0_0_30px_rgba(0,255,135,0.4)]',
        'amber'   => 'text-amber [text-shadow:0_0_30px_rgba(255,181,71,0.4)]',
        'red'     => 'text-red   [text-shadow:0_0_30px_rgba(255,92,92,0.4)]',
        'neutral' => 'text-text',
    ];

    $fmtValue = function ($v) {
        if ($v === null || $v === '') return '—';
        return $v;
    };
@endphp

@if (! empty($tiles))
    <div class="hidden md:grid grid-cols-2 lg:grid-cols-4 gap-px bg-border border border-border rounded-r12 overflow-hidden mb-10">
        @foreach ($tiles as $tile)
            @php
                $label = (string) ($tile['label'] ?? '');
                $value = $tile['value'] ?? null;
                $tone  = $tile['tone']  ?? 'neutral';
                if (! isset($borderTone[$tone])) { $tone = 'neutral'; }
                $delta = $tile['delta'] ?? null;
            @endphp
            <div class="relative overflow-hidden bg-canvas px-6 py-5 transition-colors hover:bg-slate/50">
                <div class="pointer-events-none absolute inset-0 opacity-50"
                     style="{{ $glowStyle[$tone] }}" aria-hidden="true"></div>
                <div class="relative">
                    <div class="flex items-center gap-1.5 font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase mb-3.5">
                        <span class="w-1 h-1 rounded-full {{ $dotTone[$tone] }}" aria-hidden="true"></span>
                        <span>{{ $label }}</span>
                    </div>
                    <div class="font-mono text-[40px] font-medium tracking-[-0.03em] leading-none {{ $valueGlow[$tone] }}">
                        {{ $fmtValue($value) }}
                    </div>
                    @if ($delta !== null && $delta !== '')
                        <div class="font-mono text-[11px] text-text-mid mt-2.5 tracking-[0.02em]">{{ $delta }}</div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
@endif
