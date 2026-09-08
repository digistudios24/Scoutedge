{{-- Sticky bottom nav from screen 2. Board | + FAB | Stats. --}}
<nav
    aria-label="Primary"
    class="fixed bottom-0 left-0 right-0 flex justify-around items-center px-8 pt-3 pb-7 border-t border-border backdrop-blur-nav"
    style="background: rgba(10,14,26,0.85);"
>
    <a
        href="{{ route('flags.index') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('flags.index') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-3 py-1"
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

    <a
        href="{{ route('flags.new') }}"
        wire:navigate
        class="flex items-center justify-center bg-green text-canvas rounded-r14 shadow-fab focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green focus-visible:ring-offset-2 focus-visible:ring-offset-navy"
        style="width: 48px; height: 48px; font-size: 24px; line-height: 1;"
        aria-label="File a new flag"
    >
        <span aria-hidden="true">+</span>
    </a>

    <a
        href="{{ route('stats') }}"
        wire:navigate
        class="flex flex-col items-center gap-1 {{ request()->routeIs('stats') ? 'text-text' : 'text-text-dim' }} focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r8 px-3 py-1"
        aria-label="Stats"
    >
        <svg width="22" height="22" viewBox="0 0 22 22" fill="none" aria-hidden="true">
            <path d="M3 18V10M9 18V4M15 18V13M21 18H1"
                  stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
        </svg>
        <span class="text-nano uppercase">Stats</span>
    </a>
</nav>
