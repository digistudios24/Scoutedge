<button {{ $attributes->merge([
    'type'  => 'submit',
    'class' => 'inline-flex items-center justify-center gap-2 px-6 py-3 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta hover:bg-green-dim focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-slate transition-colors',
]) }}>
    {{ $slot }}
</button>
