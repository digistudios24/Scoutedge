<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">

    <title>{{ config('app.name', 'ScoutEdge') }} — The Scouting Log</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="font-sans text-text antialiased bg-canvas min-h-screen">
    <div class="min-h-screen flex flex-col items-center justify-center px-6 py-10">
        <div class="w-full max-w-md text-center">
            <x-eyebrow color="green" class="mb-3">ScoutEdge</x-eyebrow>
            <h1 class="text-title text-text mb-4">The Scouting Log</h1>

            <p class="text-body text-text-mid leading-normal mb-10">
                File a read.<br>
                Watch it close.<br>
                Prove the edge.
            </p>

            @auth
                <a
                    href="{{ url('/dashboard') }}"
                    class="inline-flex items-center justify-center gap-2 w-full px-6 py-4 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-canvas"
                >
                    <span>Enter</span>
                    <span class="font-mono text-mono-sm opacity-60" aria-hidden="true">↵</span>
                </a>
            @else
                <a
                    href="{{ route('login') }}"
                    class="inline-flex items-center justify-center gap-2 w-full px-6 py-4 bg-green text-canvas rounded-r14 text-card uppercase font-bold tracking-widest shadow-cta focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-canvas"
                >
                    <span>Log in</span>
                    <span class="font-mono text-mono-sm opacity-60" aria-hidden="true">↵</span>
                </a>

                @if(Route::has('register'))
                    <a
                        href="{{ route('register') }}"
                        class="inline-block mt-4 text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4"
                    >
                        Or create an account
                    </a>
                @endif
            @endauth
        </div>

        <div class="mt-12">
            <a href="{{ url('/design-system') }}" class="text-nano uppercase text-text-dim hover:text-text-mid">
                /design-system
            </a>
        </div>
    </div>
</body>
</html>
