{{--
    Desktop top bar (>= md). Breadcrumb + live status dot + icon buttons.
    Hidden on mobile.

    Section name derives from the current route so the crumb stays honest
    without prop plumbing.
--}}
@php
    $section = match (true) {
        request()->routeIs('flags.index')   => 'Active Board',
        request()->routeIs('today')         => "Tonight's Slate",
        request()->routeIs('flags.new')     => 'New Flag',
        request()->routeIs('flags.edit')    => 'Edit Flag',
        request()->routeIs('flags.history') => 'History',
        request()->routeIs('stats')         => 'Stats',
        default                             => 'Terminal',
    };
@endphp

<div class="hidden md:flex justify-between items-center px-10 pt-6 pb-5 border-b border-border">
    <div class="font-mono text-[11px] text-text-dim tracking-[0.08em] uppercase">
        <span>ScoutEdge</span>
        <span class="text-slate-edge mx-2" aria-hidden="true">/</span>
        <span class="text-text">{{ $section }}</span>
    </div>

    <div class="flex items-center gap-4">
        <div class="flex items-center gap-2 font-mono text-[11px] text-green tracking-[0.12em] uppercase">
            <span class="w-1.5 h-1.5 rounded-full bg-green animate-pulse-dot" aria-hidden="true"></span>
            <span>Live</span>
        </div>

        <button type="button"
                aria-label="Search"
                class="w-8 h-8 grid place-items-center rounded-r8 text-text-mid hover:text-text hover:bg-slate transition-colors
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.5"/>
                <path d="M16.5 16.5L21 21" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
        </button>

        <button type="button"
                aria-label="Notifications"
                class="w-8 h-8 grid place-items-center rounded-r8 text-text-mid hover:text-text hover:bg-slate transition-colors
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                <path d="M18 8a6 6 0 00-12 0c0 7-3 9-3 9h18s-3-2-3-9M13.73 21a2 2 0 01-3.46 0"
                      stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
        </button>
    </div>
</div>
