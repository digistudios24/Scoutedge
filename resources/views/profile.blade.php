<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">
    <title>Profile · {{ config('app.name', 'ScoutEdge') }}</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="font-sans text-text antialiased bg-navy min-h-screen">
    <div class="min-h-screen">
        @auth
            <form method="POST" action="{{ route('logout') }}" class="fixed top-3 right-4 z-40">
                @csrf
                <button type="submit"
                    class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-r7 border border-border-soft bg-slate/70 backdrop-blur text-micro uppercase tracking-widest font-semibold text-text-mid hover:text-text hover:border-text-dim/50 hover:bg-slate transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green">
                    Sign out
                </button>
            </form>
        @endauth

        <header class="px-6 pt-5 pb-4 border-b border-border">
            <div class="max-w-2xl mx-auto">
                <x-eyebrow color="green" class="mb-2">Account</x-eyebrow>
                <h1 class="text-title text-text">Profile.</h1>
            </div>
        </header>

        <main class="pb-24 max-w-2xl mx-auto px-6 pt-6 space-y-4">
            <div class="rounded-r14 border border-border-soft bg-slate/60 px-5 py-6">
                <div class="text-eyebrow uppercase text-text-dim mb-2 tracking-widest">Signed in as</div>
                <div class="text-card text-text">{{ auth()->user()?->name ?? '—' }}</div>
                <div class="text-meta text-text-mid mt-0.5">{{ auth()->user()?->email ?? '' }}</div>
            </div>

            <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-6">
                <div class="text-eyebrow uppercase text-text-dim mb-2 tracking-widest">Coming soon</div>
                <p class="text-body text-text-mid leading-relaxed">
                    Profile editing lives outside the scouting loop for now.
                    Head back to the board to keep filing reads.
                </p>
                <a
                    href="{{ url('/dashboard') }}"
                    class="mt-4 inline-flex items-center justify-center gap-2 px-4 py-2 rounded-r10 border border-border-soft bg-slate text-text-mid text-meta uppercase font-semibold tracking-widest hover:text-text hover:border-text-dim/60 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                >
                    <span aria-hidden="true">&larr;</span>
                    Back to dashboard
                </a>
            </div>
        </main>

        @auth
            @if (auth()->user()->role === 'owner')
                <x-owner-bottom-nav />
            @endif
        @endauth
    </div>
    @livewireScripts
</body>
</html>
