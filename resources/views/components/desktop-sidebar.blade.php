{{--
    Desktop sidebar (>= md). 240px fixed rail with brand, search stub,
    nav sections, and user footer. Hidden on mobile, the bottom nav
    handles primary navigation there.

    Read-only: active state derives from route names. No mutation.

    A11y: nav landmark, each link has accessible text; icon-only search
    stub and logout button carry aria-label.
--}}
@php
    // Active-flag badge count. Guarded, if we're rendered outside an
    // authenticated owner context this is 0, no crash, no query.
    $activeCount = 0;
    if (auth()->check() && auth()->user()->role === 'owner') {
        $activeCount = \App\Models\Flag::query()
            ->forUser((int) auth()->id())
            ->active()
            ->count();
    }

    $navLink = function (string $routeName, string $label, ?string $badge = null) {
        return [
            'route'  => $routeName,
            'label'  => $label,
            'badge'  => $badge,
            'active' => request()->routeIs($routeName),
        ];
    };
@endphp

<aside
    aria-label="Primary navigation"
    class="hidden md:flex md:flex-col sticky top-0 h-screen z-[5] px-5 py-6
           border-r border-border backdrop-blur-nav bg-[rgba(5,7,14,0.7)]"
>
    {{-- Brand mark, actual ScoutEdge logo mark. --}}
    <a href="{{ route('flags.index') }}" wire:navigate
       class="flex items-center gap-3 mb-8 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green rounded-r7 -mx-1 px-1 py-0.5 group">
        <img
            src="{{ asset('images/scoutedge-logo.webp') }}"
            alt=""
            width="34" height="34"
            class="w-[34px] h-[34px] shrink-0 rounded-full transition-transform group-hover:scale-105"
            aria-hidden="true"
        >
        <span>
            <span class="block text-[15px] font-semibold tracking-[-0.01em] text-text">ScoutEdge</span>
            <span class="block font-mono text-[10px] text-text-dim tracking-[0.1em] uppercase mt-0.5">The Scouting Log</span>
        </span>
    </a>

    <div class="mb-6"></div>

    {{-- Scrollable nav body. `flex-1 min-h-0` lets this fill the space
         between the brand and the user footer at the bottom, and
         `overflow-y-auto` enables an internal scrollbar on short
         viewports (laptop screens where the full link list + footer
         exceeded 100vh and clipped the last items). `-mr-2 pr-2`
         makes the scrollbar sit in a dedicated gutter so it doesn't
         crowd the labels. --}}
    <div class="flex-1 min-h-0 overflow-y-auto scrollbar-rail -mr-2 pr-2">

    {{-- PRIMARY --}}
    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase px-3 mb-2">Primary</div>
    <nav class="flex flex-col gap-0.5" aria-label="Primary">
        {{-- Board --}}
        @php $isBoard = request()->routeIs('flags.index'); @endphp
        <a href="{{ route('flags.index') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isBoard,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isBoard,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <rect x="3" y="3" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                <rect x="14" y="3" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                <rect x="3" y="14" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
                <rect x="14" y="14" width="7" height="7" rx="1.5" stroke="currentColor" stroke-width="1.5"/>
            </svg>
            <span>Board</span>
            <span @class([
                'ml-auto font-mono text-[10px]',
                'text-green'    => $isBoard,
                'text-text-dim' => ! $isBoard,
            ])>{{ $activeCount }}</span>
        </a>

        {{-- Today --}}
        @php $isToday = request()->routeIs('today'); @endphp
        <a href="{{ route('today') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isToday,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isToday,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <circle cx="12" cy="12" r="4" stroke="currentColor" stroke-width="1.5"/>
                <path d="M12 3v2M12 19v2M3 12h2M19 12h2M5.6 5.6l1.4 1.4M17 17l1.4 1.4M17 7l1.4-1.4M5.6 18.4l1.4-1.4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
            <span>Today</span>
        </a>

        {{-- New Flag --}}
        @php $isNew = request()->routeIs('flags.new'); @endphp
        <a href="{{ route('flags.new') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isNew,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isNew,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>
            </svg>
            <span>New Flag</span>
        </a>

        {{-- Yesterday, the scoring log. Sits between Today and History
             because the emotional loop is: what did we pick → did it hit
             → history of decided flags. --}}
        @php $isYest = request()->routeIs('yesterday'); @endphp
        <a href="{{ route('yesterday') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isYest,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isYest,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M9 11l3 3 8-8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M20 12v6a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>Yesterday</span>
        </a>

        {{-- Watchlist, today's starred picks. Sits between Yesterday
             and Parlay Builder because the mental loop is: see what hit
             (yesterday) → park today's maybes (watchlist) → commit to a
             ticket (parlay). Owner-only; route middleware + mount()
             both guard. --}}
        @php $isWatch = request()->routeIs('watchlist.index'); @endphp
        <a href="{{ route('watchlist.index') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isWatch,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isWatch,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M12 3l2.4 4.9 5.4.8-3.9 3.8.9 5.4L12 15.4 7.2 17.9l.9-5.4L4.2 8.7l5.4-.8L12 3z"
                      stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
            </svg>
            <span>Watchlist</span>
        </a>

        {{-- Backtest, "which filters have historically hit?" Sits
             between Watchlist and Parlay Builder so the loop reads:
             star today's maybes (watchlist) → check which model-attribute
             combos have cashed (backtest) → commit to a ticket (parlay).
             Owner-only; route middleware + mount() guard both. --}}
        @php $isBacktest = request()->routeIs('backtest.index'); @endphp
        <a href="{{ route('backtest.index') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isBacktest,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isBacktest,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M4 20V8M10 20V4M16 20v-8M22 20H2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                <circle cx="4" cy="7" r="1.2" fill="currentColor"/>
                <circle cx="10" cy="3" r="1.2" fill="currentColor"/>
                <circle cx="16" cy="11" r="1.2" fill="currentColor"/>
            </svg>
            <span>Backtest</span>
        </a>

        {{-- Parlay Builder --}}
        @php $isParlay = request()->routeIs('parlay.builder'); @endphp
        <a href="{{ route('parlay.builder') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isParlay,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isParlay,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M4 7h16M4 12h16M4 17h10" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                <circle cx="18" cy="17" r="2.5" stroke="currentColor" stroke-width="1.5"/>
            </svg>
            <span>Parlay Builder</span>
        </a>

        {{-- Matchups, weekly NFL difficulty board. Sits between Parlay
             Builder and History because the mental loop is: plan the week
             (matchups) → draft tickets (parlay) → review decided (history).
             Owner-only; route middleware + mount() guard both. --}}
        @php $isMatch = request()->routeIs('matchups.index'); @endphp
        <a href="{{ route('matchups.index') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isMatch,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isMatch,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M4 6h7v12H4zM13 6h7v12h-7z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/>
                <path d="M11 12h2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
            <span>Matchups</span>
        </a>

        {{-- Picks Board, flat cross-sport list of every pick across the four
             sports, ranked by model probability. Sits between Matchups and
             History because the mental loop is: plan the week (matchups) →
             scan today's picks → review decided (history). Owner-only. --}}
        @php $isEdges = request()->routeIs('edges.index'); @endphp
        <a href="{{ route('edges.index') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isEdges,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isEdges,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M3 17l6-6 4 4 8-8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M14 7h7v7" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>Picks Board</span>
        </a>

        {{-- History --}}
        @php $isHist = request()->routeIs('flags.history'); @endphp
        <a href="{{ route('flags.history') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isHist,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isHist,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M4 11a7 7 0 1 0 2.05-4.95L4 8" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M4 4v4h4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                <path d="M12 7v5l3 2" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
            </svg>
            <span>History</span>
        </a>
    </nav>

    {{-- ANALYTICS --}}
    <div class="font-mono text-[10px] text-text-dim tracking-[0.14em] uppercase px-3 mt-5 mb-2">Analytics</div>
    <nav class="flex flex-col gap-0.5" aria-label="Analytics">
        @php $isStats = request()->routeIs('stats'); @endphp
        <a href="{{ route('stats') }}" wire:navigate
           @class([
               'flex items-center gap-3 px-3 py-2.5 rounded-r7 text-[13.5px] transition-colors',
               'text-text bg-gradient-to-r from-green/[0.08] to-green/[0.02] shadow-[inset_2px_0_0_#00FF87,0_0_20px_-8px_rgba(0,255,135,0.4)]' => $isStats,
               'text-text-mid hover:text-text hover:bg-white/[0.02]' => ! $isStats,
           ])>
            <svg viewBox="0 0 24 24" fill="none" class="w-4 h-4 shrink-0" aria-hidden="true">
                <path d="M3 18V10M9 18V4M15 18V13M21 18H1" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
            </svg>
            <span>Stats</span>
        </a>
    </nav>

    </div> {{-- end of scrollable nav body --}}

    {{-- Footer: user + logout. Stays pinned at the bottom because the
         scroll wrapper above owns the flex-1 slot. --}}
    <div class="pt-5 border-t border-border">
        @auth
            @php
                $u = auth()->user();
                $initial = strtoupper(mb_substr((string) ($u->name ?? '?'), 0, 1));
                $role = strtoupper((string) ($u->role ?? 'user'));
            @endphp
            <div class="flex items-center gap-2.5 px-2">
                <div class="w-8 h-8 rounded-full grid place-items-center font-mono text-[11px] font-semibold text-green
                            bg-gradient-to-br from-slate-mid to-slate border border-border-soft"
                     aria-hidden="true">
                    {{ $initial }}
                </div>
                <div class="min-w-0 flex-1">
                    <div class="text-[13px] font-medium text-text truncate">{{ $u->name ?? 'Owner' }}</div>
                    <div class="font-mono text-[10px] text-text-dim tracking-[0.06em] uppercase">{{ $role }}</div>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="shrink-0">
                    @csrf
                    <button type="submit"
                            aria-label="Sign out"
                            class="w-8 h-8 grid place-items-center rounded-r7 text-text-mid hover:text-text hover:bg-slate transition-colors
                                   focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green">
                        <svg width="14" height="14" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                            <path d="M6 2H3a1 1 0 00-1 1v10a1 1 0 001 1h3M10 11l3-3-3-3M13 8H6"
                                  stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </button>
                </form>
            </div>
        @endauth
    </div>
</aside>
