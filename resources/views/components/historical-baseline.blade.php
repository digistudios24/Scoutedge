@props(['result' => null])

@php
    use App\Dtos\BaselineResult;

    $hasResult = $result instanceof BaselineResult;

    if ($hasResult) {
        $pct = (int) round($result->rate * 100);
        $color = match (true) {
            $result->rate >= 0.5  => 'green',
            $result->rate >= 0.3  => 'amber',
            default               => 'watch',
        };
    }
@endphp

@if ($hasResult)
    <div {{ $attributes->merge(['class' => 'flex items-center gap-2 text-xs text-text-mid']) }}>
        <span class="uppercase tracking-wide text-nano text-text-dim">Historical</span>
        <x-mono-number size="sm" :color="$color">{{ $pct }}%</x-mono-number>
        <span class="text-text-dim">hit rate</span>
        <span class="text-text-dim">·</span>
        <span class="text-text-mid">n=<x-mono-number size="sm" color="text-mid">{{ $result->sample_size }}</x-mono-number></span>
    </div>
@else
    <div {{ $attributes->merge(['class' => 'text-xs text-text-dim italic']) }}>
        Insufficient sample &middot; file more flags with these factors
    </div>
@endif
