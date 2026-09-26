{{--
    Yesterday skeleton — mirrors the real /yesterday layout so nothing
    jumps when the graded snapshot rows swap in.
--}}
<div class="max-w-3xl mx-auto pt-8 pb-24 px-4 md:px-0">

    <div class="mb-1 font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
        The Scouting Log · Results
    </div>
    <div class="flex items-baseline gap-3">
        <h1 class="text-[26px] md:text-[32px] font-semibold tracking-tight text-text">
            Loading yesterday
        </h1>
        <span class="relative flex h-2.5 w-2.5" aria-hidden="true">
            <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-green opacity-75"></span>
            <span class="relative inline-flex rounded-full h-2.5 w-2.5 bg-green"></span>
        </span>
    </div>

    {{-- Stat tile skeletons --}}
    <section class="mt-6 grid grid-cols-3 gap-3 animate-pulse" aria-hidden="true">
        @foreach([1, 2, 3] as $i)
            <div class="rounded-r10 border border-border-soft bg-slate/50 px-4 py-3">
                <div class="h-2 w-16 rounded bg-slate-mid/50"></div>
                <div class="mt-2 h-5 w-12 rounded bg-slate-mid/70"></div>
                <div class="mt-1 h-2 w-20 rounded bg-slate-mid/40"></div>
            </div>
        @endforeach
    </section>

    {{-- Pick row skeletons --}}
    <section class="mt-6 space-y-2 animate-pulse" aria-hidden="true">
        @foreach([1, 2, 3, 4, 5, 6, 7, 8] as $r)
            <article class="flex items-center gap-3 rounded-r12 border border-border-soft bg-slate/40 px-3 py-2.5">
                <div class="w-8 h-8 rounded-full bg-slate-mid/70"></div>
                <div class="flex-1 space-y-2">
                    <div class="h-3 w-40 rounded bg-slate-mid/70"></div>
                    <div class="h-2 w-24 rounded bg-slate-mid/50"></div>
                </div>
                <div class="w-14 h-6 rounded bg-slate-mid/60"></div>
            </article>
        @endforeach
    </section>

</div>
