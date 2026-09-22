<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="color-scheme" content="dark">

        <title>{{ config('app.name', 'ScoutEdge') }}</title>

        {{-- Brand icon set. Same webp for both since one file serves all
             modern browsers + iOS home-screen shortcuts. --}}
        <link rel="icon" type="image/webp" href="{{ asset('images/scoutedge-logo.webp') }}">
        <link rel="apple-touch-icon" href="{{ asset('images/scoutedge-logo.webp') }}">

        <link rel="preconnect" href="https://fonts.googleapis.com">
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
        <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans text-text antialiased bg-canvas">
        <div class="min-h-screen flex flex-col items-center justify-center px-6 py-10">
            <div class="w-full max-w-md">
                <a href="{{ url('/') }}" class="block text-center mb-8 group focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 py-2"
                   aria-label="Back to the ScoutEdge home page">
                    <img
                        src="{{ asset('images/scoutedge-logo.webp') }}"
                        alt="ScoutEdge"
                        width="96" height="96"
                        class="mx-auto mb-4 w-24 h-24 rounded-full shadow-[0_0_24px_rgba(0,255,135,0.15)] transition-transform group-hover:scale-105"
                    >
                    <div class="text-eyebrow text-green uppercase mb-2 group-hover:text-white transition-colors">ScoutEdge</div>
                    <h1 class="text-title text-text group-hover:text-green transition-colors">The Scouting Log</h1>
                </a>

                <div class="bg-slate border border-border rounded-r14 p-6 shadow-cta/20">
                    {{ $slot }}
                </div>

                <div class="text-center mt-6">
                    <a href="{{ url('/') }}"
                       class="inline-flex items-center gap-1 text-meta text-text-mid hover:text-text underline decoration-border-soft underline-offset-4 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded"
                       aria-label="Back to home">
                        <span aria-hidden="true">←</span> Back to home
                    </a>
                </div>
            </div>
        </div>
    </body>
</html>
