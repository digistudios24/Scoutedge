<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="color-scheme" content="dark">

    <title>Subscription inactive · ScoutEdge</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@300;400;500;600;700&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">

    @vite(['resources/css/app.css'])
</head>
<body class="font-sans text-text antialiased bg-canvas">
    <div class="min-h-screen flex flex-col items-center justify-center px-6 py-10">
        <div class="w-full max-w-md text-center">
            <div class="text-eyebrow text-green uppercase tracking-widest mb-2">
                ScoutEdge
            </div>

            <div class="bg-slate border border-border rounded-r14 p-6 mt-6">
                <div
                    class="mx-auto mb-4 rounded-full bg-navy border border-border flex items-center justify-center"
                    style="width: 44px; height: 44px;"
                    aria-hidden="true"
                >
                    <span class="block rounded-full bg-amber" style="width: 10px; height: 10px;"></span>
                </div>

                <h1 class="text-title text-text">Your subscription isn't active.</h1>

                <p class="text-body text-text-mid leading-normal mt-3">
                    Today's card is paused until your subscription is reactivated.
                </p>

                <p class="text-body text-text-mid leading-normal mt-3">
                    Reactivate via Whop, or contact
                    <a
                        href="mailto:digistudios24@gmail.com"
                        class="text-green hover:underline"
                    >digistudios24@gmail.com</a>.
                </p>

                @auth
                    <form method="POST" action="{{ route('logout') }}" class="mt-6">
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
    </div>
</body>
</html>
