<button {{ $attributes->merge([
    'type'  => 'submit',
    'class' => 'inline-flex items-center justify-center px-6 py-3 bg-transparent text-red border border-red/25 rounded-r10 text-meta uppercase font-bold tracking-widest hover:bg-red/10 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red focus-visible:ring-offset-2 focus-visible:ring-offset-slate transition-colors',
]) }}>
    {{ $slot }}
</button>
