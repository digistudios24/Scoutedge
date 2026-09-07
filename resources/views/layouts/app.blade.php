<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="color-scheme" content="dark">

        <title>{{ config('app.name', 'ScoutEdge') }}</title>

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="font-sans text-text antialiased bg-navy min-h-screen">
        <div class="min-h-screen">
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
