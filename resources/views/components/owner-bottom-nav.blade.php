{{-- Sticky bottom nav — Board · Today · + FAB · Stats · History.
     Five evenly-spaced slots (justify-around); the FAB is the 3rd slot
     so it reads as the visual pivot. Icon size stays 22px and label size
     stays text-nano (10px) so nothing shrinks at 375px. Horizontal padding
     tightened to px-2 to give 5 slots room without the labels crowding. --}}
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

    {{-- History (decided-flag review loop) --}}
    <a
        href="{{ route('flags.history') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('flags.history') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-1.5 py-1"
        aria-label="History"
    >
        {{-- Clock-with-arrow glyph — signals "look back". --}}
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <path d="M4 11a7 7 0 1 0 2.05-4.95L4 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M4 4v4h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            <path d="M11 7v4.5l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
        <span class="text-nano uppercase">History</span>
    </a>
</nav>
