<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="dark">
    <title>@yield('title', 'ScoutEdge')</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css'])
</head>
<body class="font-sans text-text antialiased bg-canvas min-h-screen">
    <div class="min-h-screen flex flex-col items-center justify-center px-6 py-16">
        <div class="text-center max-w-md">
            <div class="font-mono text-mono-hero text-text-dim mb-6">@yield('code', '?')</div>

            <div class="text-eyebrow text-green uppercase mb-3">ScoutEdge</div>

            <h1 class="text-title text-text mb-4">@yield('message', 'Something went sideways.')</h1>

            <p class="text-body text-text-mid mb-8 leading-relaxed">
                @yield('detail', 'Head back to the board and try again.')
            </p>

            <a href="@yield('cta_href', '/')"
               class="inline-flex items-center justify-center px-6 py-3
                      bg-green text-canvas rounded-r12 shadow-cta
                      text-[13px] font-bold tracking-[0.06em] uppercase
                      hover:opacity-90 transition-opacity">
                @yield('cta_label', 'Back to home')
            </a>
        </div>
    </div>
</body>
</html>
