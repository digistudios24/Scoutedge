@props(['value'])

<label {{ $attributes->merge([
    'class' => 'block text-eyebrow uppercase text-text-mid mb-2',
]) }}>
    {{ $value ?? $slot }}
</label>
