{{--
    Password input with a show/hide toggle. Drop-in replacement for
    <x-text-input type="password" ... /> on the auth pages.

    Alpine state is scoped to this component instance so multiple
    password inputs on the same page (register has two) toggle
    independently. `x-cloak` keeps the hidden-state icon from flashing
    on first paint while Alpine hydrates.

    All attributes pass through — wire:model, id, name, autocomplete,
    required, autofocus — so the field still integrates with Livewire
    + browser password managers like a normal input. We only strip the
    static `type` attribute so Alpine's x-bind:type is the sole source
    of truth.
--}}
<div x-data="{ show: false }" class="relative">
    <input x-bind:type="show ? 'text' : 'password'"
           {{ $attributes->except('type')->merge([
               'class' => 'w-full px-4 py-3 pr-12 bg-slate-mid border border-border-soft rounded-r12 text-card text-text placeholder-text-dim focus:border-green focus:outline-none focus:ring-1 focus:ring-green transition-colors',
           ]) }}>

    <button type="button"
            x-on:click="show = !show"
            x-bind:aria-label="show ? 'Hide password' : 'Show password'"
            tabindex="-1"
            class="absolute right-2 top-1/2 -translate-y-1/2 flex items-center justify-center w-9 h-9 rounded-r8 text-text-dim hover:text-text transition-colors focus:outline-none focus-visible:ring-2 focus-visible:ring-green">
        {{-- Eye (shown when password is masked, i.e. show=false) --}}
        <svg x-show="!show" x-cloak xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
             fill="none" stroke="currentColor" stroke-width="1.75"
             stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5" aria-hidden="true">
            <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/>
            <circle cx="12" cy="12" r="3"/>
        </svg>
        {{-- Eye-off (shown when password is visible, i.e. show=true) --}}
        <svg x-show="show" x-cloak xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"
             fill="none" stroke="currentColor" stroke-width="1.75"
             stroke-linecap="round" stroke-linejoin="round" class="w-5 h-5" aria-hidden="true">
            <path d="M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 10 8 10 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07A3 3 0 1 1 9.88 9.88"/>
            <path d="M6.61 6.61A13.5 13.5 0 0 0 2 12s3 8 10 8a9.74 9.74 0 0 0 5.39-1.61"/>
            <line x1="2" x2="22" y1="2" y2="22"/>
        </svg>
    </button>
</div>
