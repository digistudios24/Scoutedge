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

    {{-- Today's date, real. Replaces the old hardcoded "Live" pill (which
         claimed live-ness with no ping) + dead Search / Notification
         stubs — chrome is now honest and read-only. --}}
    <div class="font-mono text-[11px] text-text-dim tracking-[0.08em] uppercase">
        {{ \Carbon\CarbonImmutable::now(config('app.timezone'))->isoFormat('ddd, MMM D') }}
    </div>
</div>
