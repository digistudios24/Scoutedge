@props(['messages'])

@if ($messages)
    <ul {{ $attributes->merge(['class' => 'text-meta text-amber space-y-1']) }} role="alert" aria-live="polite">
        @foreach ((array) $messages as $message)
            <li>{{ $message }}</li>
        @endforeach
    </ul>
@endif
