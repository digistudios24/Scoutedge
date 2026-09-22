<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="color-scheme" content="dark">

        <title>{{ config('app.name', 'ScoutEdge') }}</title>

        <link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/scoutedge-logo.webp') }}">

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="font-sans text-text antialiased bg-navy min-h-screen">
        <div class="min-h-screen">
            {{-- Persistent top-right sign-out button. Reads as a pill with
                 border + subtle slate fill so it's obviously interactive,
                 without screaming at the eye. --}}
            @auth
                <form method="POST" action="{{ route('logout') }}"
                      class="fixed top-3 right-4 z-40">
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
            @endauth

            {{-- Slot for the top-of-page context (title / eyebrow / range picker). --}}
            @if (isset($header))
                <header class="px-6 pt-5 pb-4 border-b border-border">
                    <div class="max-w-2xl mx-auto">
                        {{ $header }}
                    </div>
                </header>
            @endif

            <main class="pb-24 max-w-2xl mx-auto">
                {{ $slot }}
            </main>

            {{-- Bottom nav (owner only) — Board | + FAB | Stats. Rendered when user is owner. --}}
            @auth
                @if (auth()->user()->role === 'owner')
                    <x-owner-bottom-nav />
                @endif
            @endauth
        </div>
        @livewireScripts
    </body>
</html>
