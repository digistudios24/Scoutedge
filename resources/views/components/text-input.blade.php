@props(['disabled' => false])

<input @disabled($disabled) {{ $attributes->merge([
    'class' => 'w-full px-4 py-3 bg-slate-mid border border-border-soft rounded-r12 text-card text-text placeholder-text-dim focus:border-green focus:outline-none focus:ring-1 focus:ring-green transition-colors disabled:opacity-60 disabled:cursor-not-allowed',
]) }}>
