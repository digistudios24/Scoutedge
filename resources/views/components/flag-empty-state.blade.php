@props(['href' => '/flags/new'])

<div {{ $attributes->merge(['class' => 'flex flex-col items-center text-center px-6 py-12']) }}>
    <div class="mb-6" aria-hidden="true">
        <svg width="56" height="56" viewBox="0 0 56 56" fill="none">
            <circle cx="28" cy="28" r="27" stroke="#252D42" stroke-width="1"/>
            <circle cx="28" cy="28" r="4" fill="#00FF87"/>
            <circle cx="28" cy="28" r="10" fill="none" stroke="#00FF87" stroke-opacity="0.3" stroke-width="1"/>
            <circle cx="28" cy="28" r="18" fill="none" stroke="#00FF87" stroke-opacity="0.12" stroke-width="1"/>
        </svg>
    </div>

    <x-eyebrow color="green" class="mb-3">Nothing open</x-eyebrow>

    <h2 class="text-title text-text mb-2">The edge starts here.</h2>
    <p class="text-body text-text-mid mb-8">File your first read.</p>

    <a
        href="{{ $href }}"
        class="inline-flex items-center justify-center gap-2 px-6 py-3 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy"
    >
        <span>File Flag</span>
        <span class="font-mono text-mono-sm opacity-60" aria-hidden="true">↵</span>
    </a>
</div>
