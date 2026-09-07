@props(['status'])

@if ($status)
    <div {{ $attributes->merge(['class' => 'text-meta text-green']) }} role="status">
        {{ $status }}
    </div>
@endif
