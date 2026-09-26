{{--
    Today skeleton — rendered instantly while the real Today component
    hydrates. Structured to match the real page's layout so nothing
    jumps when the real content swaps in.

    - Sport toggle row (static)
    - Skeleton header + subhead
    - Podium skeleton (top-3 rank chips)
    - Three game-card skeletons

    Pure CSS pulse; no JS, no data. Reads under 5 KB.
--}}
@php
    $sportLabel = strtoupper($sport ?? 'MLB');
@endphp

<div class="max-w-3xl mx-auto pt-8 pb-24 px-4 md:px-0">

    {{-- Eyebrow --}}
    <div class="mb-1 font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
        The Scouting Log · Today
    </div>

    {{-- Loading header with a live pulsing green dot --}}
    <div class="flex items-baseline gap-3">
        <h1 class="text-[26px] md:text-[32px] font-semibold tracking-tight text-text">
            Loading {{ $sportLabel }} slate
        </h1>
        <span class="relative flex h-2.5 w-2.5" aria-hidden="true">
            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green opacity-75"></span>
            <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green"></span>
        </span>
    </div>
    <p class="mt-1 text-meta text-text-mid">
        Pulling live schedules, lineups, and Vegas totals. First scout in under a second.
    </p>

    {{-- Sport toggle skeleton --}}
    <div class="mt-4 inline-flex items-center gap-1 rounded-r10 bg-slate-mid/60 border border-border-soft p-1">
        <span class="px-3 py-1.5 rounded-r7 text-mono-sm font-semibold tracking-widest uppercase bg-green/15 text-green">
            {{ $sportLabel === 'MLB' ? 'MLB' : 'NFL' }}
        </span>
        <span class="px-3 py-1.5 text-mono-sm font-semibold tracking-widest uppercase text-text-dim">
            {{ $sportLabel === 'MLB' ? 'NFL' : 'MLB' }}
        </span>
    </div>

    {{-- Podium skeleton — 3 rank rows, pulsing --}}
    <section class="mt-6 space-y-2 animate-pulse" aria-hidden="true">
        @foreach([1, 2, 3, 4] as $i)
            <article class="flex items-center gap-3 rounded-r12 border border-border-soft bg-slate/40 px-3 py-3">
                <div class="w-8 h-8 rounded-full bg-slate-mid/70"></div>
                <div class="flex-1 space-y-2">
                    <div class="h-3 w-40 rounded bg-slate-mid/70"></div>
                    <div class="h-2 w-24 rounded bg-slate-mid/50"></div>
                </div>
                <div class="w-10 h-6 rounded bg-slate-mid/70"></div>
            </article>
        @endforeach
    </section>

    {{-- Two game-card skeletons --}}
    <section class="mt-6 space-y-4 animate-pulse" aria-hidden="true">
        @foreach([1, 2] as $g)
            <div class="rounded-r14 border border-border-soft bg-slate/50 p-4">
                <div class="flex items-center justify-between">
                    <div class="h-3 w-32 rounded bg-slate-mid/60"></div>
                    <div class="h-3 w-16 rounded bg-slate-mid/40"></div>
                </div>
                <div class="mt-4 space-y-3">
                    @foreach([1, 2, 3] as $r)
                        <div class="flex items-center gap-3">
                            <div class="w-10 h-10 rounded-full bg-slate-mid/60"></div>
                            <div class="flex-1 space-y-1.5">
                                <div class="h-3 w-36 rounded bg-slate-mid/60"></div>
                                <div class="h-2 w-20 rounded bg-slate-mid/40"></div>
                            </div>
                            <div class="w-12 h-6 rounded bg-slate-mid/60"></div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach
    </section>

</div>
