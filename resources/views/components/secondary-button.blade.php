<button {{ $attributes->merge([
    'type'  => 'button',
    'class' => 'inline-flex items-center justify-center px-4 py-2 bg-transparent text-text-mid border border-border-soft rounded-r10 text-meta uppercase font-semibold tracking-widest hover:text-text hover:border-text-mid focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-slate transition-colors',
]) }}>
    {{ $slot }}
</button>
