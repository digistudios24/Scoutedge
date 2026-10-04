{{-- Sticky bottom nav — Board · Today · + FAB · Stats · More.
     Five evenly-spaced slots (justify-around); the FAB is the 3rd slot
     so it reads as the visual pivot. The 5th slot is a More button that
     opens a bottom sheet with the rest of the primary pages (Yesterday,
     Watchlist, Backtest, Parlay Builder, Matchups, Picks Board, History)
     so mobile users can reach every surface the sidebar carries on desktop.
     Icon size stays 22px and label size stays text-nano (10px) so nothing
     shrinks at 375px. --}}
<div x-data="{ moreOpen: false }" @keydown.escape.window="moreOpen = false">
<nav
    aria-label="Primary"
    class="md:hidden fixed bottom-0 left-0 right-0 flex justify-around items-center px-2 pt-3 pb-[calc(1.75rem+env(safe-area-inset-bottom))] border-t border-border backdrop-blur-nav z-50"
    style="
        background: rgba(10,14,26,0.85);
        transform: translateZ(0);
        -webkit-transform: translateZ(0);
        will-change: transform;
        -webkit-backface-visibility: hidden;
    "
>
    {{-- Board --}}
    <a
        href="{{ route('flags.index') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('flags.index') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-1.5 py-1"
        aria-label="Board"
    >
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <rect x="3"  y="3"  width="7" height="7" rx="1.5" fill="currentColor"/>
            <rect x="12" y="3"  width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
            <rect x="3"  y="12" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
            <rect x="12" y="12" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
        </svg>
        <span class="text-nano uppercase">Board</span>
    </a>

    {{-- Today (daily slate) --}}
    <a
        href="{{ route('today') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('today') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-1.5 py-1"
        aria-label="Today's slate"
    >
        {{-- Sun-over-horizon glyph — signals "today". --}}
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <circle cx="11" cy="12" r="4" stroke="currentColor" stroke-width="1.5"/>
            <path d="M11 3v2M11 19v0M3 12h2M17 12h2M5.2 6.2l1.4 1.4M15.4 7.6l1.4-1.4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            <path d="M2 18h18" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
        <span class="text-nano uppercase">Today</span>
    </a>

    {{-- + FAB — kept at the visual center of the row so it reads as the
         primary action of the app. --}}
    <a
        href="{{ route('flags.new') }}"
        wire:navigate
        class="flex items-center justify-center bg-green text-canvas rounded-r14 shadow-fab focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy"
        style="width: 48px; height: 48px; font-size: 24px; line-height: 1;"
        aria-label="File a new flag"
    >
        <span aria-hidden="true">+</span>
    </a>

    {{-- Stats --}}
    <a
        href="{{ route('stats') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('stats') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-1.5 py-1"
        aria-label="Stats"
    >
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <path d="M3 18V10M9 18V4M15 18V13M21 18H1"
                  stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
        <span class="text-nano uppercase">Stats</span>
    </a>

    {{-- More — opens a bottom sheet listing the pages that don't fit into
         the primary 4 slots. Keeps mobile parity with the desktop sidebar. --}}
    @php
        // Highlight the More button when the active route lives inside the sheet.
        $moreRoutes = ['yesterday', 'watchlist.index', 'backtest.index', 'parlay.builder', 'matchups.index', 'edges.index', 'flags.history'];
        $onMoreRoute = false;
        foreach ($moreRoutes as $r) {
            if (request()->routeIs($r)) { $onMoreRoute = true; break; }
        }
    @endphp
    <button
        type="button"
        @click="moreOpen = true"
        class="flex flex-col items-center gap-1 {{ $onMoreRoute ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-1.5 py-1"
        aria-label="More pages"
        aria-haspopup="dialog"
        :aria-expanded="moreOpen"
    >
        {{-- Three horizontal dots in a stacked ellipsis — signals "more." --}}
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <circle cx="5"  cy="11" r="1.5" fill="currentColor"/>
            <circle cx="11" cy="11" r="1.5" fill="currentColor"/>
            <circle cx="17" cy="11" r="1.5" fill="currentColor"/>
        </svg>
        <span class="text-nano uppercase">More</span>
    </button>
</nav>

{{-- Bottom sheet overlay — opens when the More button is tapped. --}}
<div
    x-show="moreOpen"
    x-transition.opacity.duration.150ms
    @click="moreOpen = false"
    class="md:hidden fixed inset-0 bg-black/60 z-40"
    style="display: none;"
    aria-hidden="true"
></div>

<div
    x-show="moreOpen"
    x-transition:enter="transition ease-out duration-200"
    x-transition:enter-start="translate-y-full"
    x-transition:enter-end="translate-y-0"
    x-transition:leave="transition ease-in duration-150"
    x-transition:leave-start="translate-y-0"
    x-transition:leave-end="translate-y-full"
    role="dialog"
    aria-label="More pages"
    aria-modal="true"
    class="md:hidden fixed left-0 right-0 bottom-0 z-50 rounded-t-r14 border-t border-border backdrop-blur-nav pb-[calc(1.75rem+env(safe-area-inset-bottom))]"
    style="background: rgba(10,14,26,0.95); display: none;"
>
    {{-- Drag handle --}}
    <div class="flex justify-center pt-3 pb-1" @click="moreOpen = false">
        <span class="h-1 w-10 rounded-full bg-text-dim/60" aria-hidden="true"></span>
    </div>

    <div class="px-4 pt-2 pb-4">
        <div class="font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase mb-3">
            More
        </div>

        <nav aria-label="More pages" class="grid grid-cols-2 gap-2">
            @php
                $sheet = [
                    ['yesterday',       'Yesterday',     'Last night’s picks + grading', 'M8 7h8M8 11h5M4 4h16a1 1 0 0 1 1 1v14l-4-3H5a1 1 0 0 1-1-1V5a1 1 0 0 1 1-1z'],
                    ['watchlist.index', 'Watchlist',     'Picks you starred today',       'M11 3l2.472 5.009 5.528.804-4 3.9.944 5.503L11 15.6l-4.944 2.6.944-5.5-4-3.9 5.528-.805z'],
                    ['backtest.index',  'Backtest',      'Which filters actually hit',    'M3 18V10M9 18V4M15 18V13M21 18H1'],
                    ['parlay.builder',  'Parlay Builder','Build 3-leg tickets',           'M4 7h16M4 12h16M4 17h10'],
                    ['matchups.index',  'Matchups',      'NFL weekly difficulty board',   'M4 5h7v14H4zM13 5h7v14h-7z'],
                    ['edges.index',     'Picks Board',   'Cross-sport ranked list',       'M3 11l9-9 9 9M5 11v10h14V11'],
                    ['flags.history',   'History',       'Decided flags · review loop',   'M4 11a7 7 0 1 0 2.05-4.95L4 8M4 4v4h4M11 7v4.5l3 2'],
                ];
            @endphp

            @foreach ($sheet as [$routeName, $label, $sub, $pathD])
                <a href="{{ route($routeName) }}"
                   wire:navigate
                   @click="moreOpen = false"
                   @class([
                       'flex items-start gap-3 p-3 rounded-r10 border transition-colors',
                       'border-green/50 bg-green/10'                                 => request()->routeIs($routeName),
                       'border-border-soft bg-slate/40 hover:border-text-dim/50'     => ! request()->routeIs($routeName),
                   ])>
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" class="shrink-0 mt-0.5" aria-hidden="true">
                        <path d="{{ $pathD }}" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                    <div class="min-w-0">
                        <div class="text-text font-medium leading-tight text-[14px]">{{ $label }}</div>
                        <div class="text-text-dim text-[11px] leading-snug mt-0.5">{{ $sub }}</div>
                    </div>
                </a>
            @endforeach
        </nav>

        {{-- Sign out as the last option — mirrors the sidebar's structure. --}}
        <form method="POST" action="{{ route('logout') }}" class="mt-3">
            @csrf
            <button type="submit"
                    class="w-full flex items-center justify-center gap-2 px-3 py-2.5 rounded-r10
                           border border-border-soft bg-slate/40 text-text-mid
                           hover:text-text hover:border-text-dim/50 transition-colors
                           text-[12px] uppercase tracking-widest font-semibold">
                <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                    <path d="M6 2H3a1 1 0 00-1 1v10a1 1 0 001 1h3M10 11l3-3-3-3M13 8H6"
                          stroke="currentColor" stroke-width="1.5"
                          stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
                Sign out
            </button>
        </form>
    </div>
</div>
</div>
