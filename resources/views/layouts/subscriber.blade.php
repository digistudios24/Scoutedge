<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="color-scheme" content="dark">

        <title>{{ $title ?? config('app.name', 'ScoutEdge') }}</title>

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @livewireStyles
    </head>
    <body class="font-sans text-text antialiased bg-canvas min-h-screen">
        <div class="min-h-screen flex flex-col">

            {{-- Top strip: wordmark centre, logout right. No board/stats
                 links — subscribers never see owner surfaces (BR-011). --}}
            <header class="relative px-6 pt-5 pb-3 border-b border-border">
                <div class="max-w-2xl mx-auto flex items-center justify-between">
                    <div class="w-16"></div>
                    <div class="text-eyebrow text-green uppercase tracking-widest">
                        ScoutEdge
                    </div>
                    <div class="w-16 text-right">
                        @auth
                            <form method="POST" action="{{ route('logout') }}" class="inline">
                                @csrf
                                <button
                                    type="submit"
                                    class="text-micro text-text-dim hover:text-text uppercase tracking-widest"
                                >
                                    Log out
                                </button>
                            </form>
                        @endauth
                    </div>
                </div>
            </header>

            {{-- Page header slot (title / eyebrow), like layouts.app --}}
            @if (isset($header))
                <section class="px-6 pt-5 pb-4 border-b border-border">
                    <div class="max-w-2xl mx-auto">
                        {{ $header }}
                    </div>
                </section>
            @endif

            <main class="flex-1 max-w-2xl w-full mx-auto px-6 py-6">
                {{ $slot }}
            </main>

            <footer class="px-6 py-6 text-center">
                <p class="text-nano uppercase tracking-widest text-text-dim">
                    Reads are opinion, not advice. Bet responsibly.
                </p>
            </footer>
        </div>
        @livewireScripts
    </body>
</html>
