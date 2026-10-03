{{--
    Owner desktop layout.

    < 768px : falls through to the SAME chrome as layouts.app —
              fixed sign-out pill, no side rail, bottom nav.
    >= 768px: sidebar + top bar + terminal-style main.

    Only ONE {{ $slot }} render so no Livewire root-id duplication. The
    chrome flips via responsive utility classes on the individual pieces.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">

    <title>{{ $title ?? config('app.name', 'ScoutEdge') }}</title>

    <link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
    <link rel="apple-touch-icon" href="{{ asset('images/scoutedge-logo.webp') }}">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=Instrument+Serif:ital@0;1&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
    @stack('styles')
</head>
<body class="font-sans text-text antialiased bg-navy md:bg-canvas min-h-screen">

    {{-- Ambient stars + aurora, behind everything. Desktop-only so the
         mobile experience stays byte-for-byte identical to layouts.app. --}}
    <div class="hidden md:block">
        <x-ambient-stars />
    </div>

    {{-- Mobile sign-out pill (identical to layouts.app). Hidden at md+.
         Also hidden on the flag-log form routes where it collided
         with the form's own × Cancel button at top-right. --}}
    @auth
    @if(! request()->routeIs('flags.new', 'flags.edit'))
        <form method="POST" action="{{ route('logout') }}"
              class="md:hidden fixed top-3 right-4 z-40">
            @csrf
            <button type="submit"
                class="inline-flex items-center gap-1.5
                    px-3 py-1.5 rounded-r7
                    border border-border-soft bg-slate/70 backdrop-blur
                    text-micro uppercase tracking-widest font-semibold
                    text-text-mid hover:text-text hover:border-text-dim/50 hover:bg-slate
                    transition-colors
                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green">
                <svg width="12" height="12" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                    <path d="M6 2H3a1 1 0 00-1 1v10a1 1 0 001 1h3M10 11l3-3-3-3M13 8H6"
                          stroke="currentColor" stroke-width="1.5"
                          stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                Sign out
            </button>
        </form>
    @endif
    @endauth

    {{-- App shell. On mobile it's a plain stack (grid disabled), on desktop
         it's a 240px sidebar + fluid main column grid. --}}
    <div class="relative z-[1] min-h-screen md:grid md:grid-cols-[240px_1fr]">
        <x-desktop-sidebar />

        <div class="min-w-0">
            <x-desktop-topbar />

            <main class="pt-14 pb-24 max-w-2xl mx-auto md:pt-0 md:max-w-[1400px] md:pb-16 md:px-10 md:py-8">
                {{ $slot }}
            </main>

            {{-- Owner bottom nav — mobile only. Suppressed on the flag-log
                 routes because that page ships its own sticky "File Flag"
                 CTA at the same z + bottom position and two stacked bars
                 covered the nav so the user had no way out.  --}}
            @auth
                @if (auth()->user()->role === 'owner' && ! request()->routeIs('flags.new', 'flags.edit'))
                    <x-owner-bottom-nav />
                @endif
            @endauth
        </div>
    </div>

    @livewireScripts
</body>
</html>
