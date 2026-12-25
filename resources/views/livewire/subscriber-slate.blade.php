<section class="mt-8 space-y-3" aria-label="Tonight's model picks">
    @php
        $counts  = $this->sportCounts;
        $record  = $this->modelRecord;
        $watched = $this->watchedKeys;
        $watchedSet = array_flip($watched);
        $total   = count($this->topPicks);
        $fmtTime = function (string $t): string {
            if ($t === '') return '';
            try { return \Carbon\CarbonImmutable::createFromFormat('H:i', $t)->format('g:i A'); } catch (\Throwable) { return $t; }
        };
    @endphp

    <div class="flex items-end justify-between gap-3 flex-wrap">
        <div>
            <x-eyebrow color="green">Model picks</x-eyebrow>
            <h2 class="text-card text-text font-semibold mt-1">
                {{ $sport === 'NFL' ? 'Anytime touchdown' : 'Anytime goal' }} · every game on the slate
            </h2>
        </div>
        <div class="inline-flex rounded-r7 border border-border-soft overflow-hidden" role="tablist" aria-label="Sport">
            @foreach ($counts as $s => $n)
                <button type="button" role="tab" wire:click="setSport('{{ $s }}')"
                        aria-selected="{{ $sport === $s ? 'true' : 'false' }}"
                        class="px-3 py-1.5 text-nano font-semibold uppercase tracking-widest {{ $loop->first ? '' : 'border-l border-border-soft' }} {{ $sport === $s ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text' }}">
                    {{ $s }} <span class="font-mono text-text-dim">{{ $n }}</span>
                </button>
            @endforeach
        </div>
    </div>

    @if (! empty($record))
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-1 font-mono text-mono-xs text-text-mid tracking-[0.04em]"
             aria-label="Model record by tier, last 90 days">
            <span class="text-nano uppercase tracking-widest text-text-dim font-sans">Model record · 90d</span>
            @foreach ($record as $tierName => $rec)
                <span>
                    <span class="uppercase">{{ $tierName }}</span>
                    <span class="{{ $tierName === 'elite' ? 'text-green' : ($tierName === 'target' ? 'text-amber' : 'text-text') }}">{{ (int) round($rec['rate'] * 100) }}%</span>
                    <span class="text-text-dim">({{ $rec['hits'] }}/{{ $rec['samples'] }})</span>
                </span>
            @endforeach
        </div>
    @endif

    @if ($total === 0)
        <div class="rounded-r14 border border-border bg-slate p-6 text-center">
            <x-eyebrow color="dim">No {{ $sport }} picks yet</x-eyebrow>
            <p class="text-body text-text-mid mt-2 max-w-sm mx-auto">
                {{ ($counts[$sport] ?? 0) === 0 ? 'There are no games on the slate today.' : 'Picks are being built for the slate. Check back in a few minutes.' }}
            </p>
        </div>
    @else
        <x-parlay-panel :parlays="$this->gameParlays" :pool="$this->parlayPool" :slip="$this->mySlip"
                        :watched="$watched" :sport="$sport" :can-analyze="false" />

        <ol class="space-y-2" aria-label="Picks ranked by chance to score">
            @foreach ($picks as $i => $p)
                @php $starred = isset($watchedSet[$sport.'|'.($p['name'] ?? '')]); @endphp
                <li wire:key="sub-pick-{{ $sport }}-{{ $p['_gameIndex'] }}-{{ $p['_playerIndex'] }}"
                    class="rounded-r14 border border-border bg-slate px-4 py-3">
                    <div class="flex items-start justify-between gap-3">
                        <div class="flex items-start gap-3 min-w-0">
                            <span class="font-mono text-mono-xs text-text-dim tabular-nums pt-1 w-5 shrink-0">{{ $i + 1 }}</span>
                            <div class="min-w-0">
                                <div class="text-card text-text font-semibold truncate">{{ $p['name'] ?? '' }}
                                    @if (($p['insight']['leg'] ?? null) === 'BEST')
                                        <span class="text-nano font-bold uppercase tracking-widest text-green">Best leg</span>
                                    @endif
                                </div>
                                <div class="font-mono text-mono-xs text-text-dim">
                                    {{ $p['team'] ?? '' }} · {{ $p['position'] ?? '' }} · {{ $p['_matchup'] }}
                                    @if ($p['_gameTime'] !== '') · {{ $fmtTime($p['_gameTime']) }} ET @endif
                                    @if (($p['injury']['status'] ?? null) === 'Day-To-Day')
                                        <span class="font-sans text-nano font-bold uppercase tracking-widest text-amber">DTD</span>
                                    @endif
                                </div>
                            </div>
                        </div>
                        <button type="button" wire:click="toggleWatch({{ (int) $p['_gameIndex'] }}, {{ (int) $p['_playerIndex'] }})"
                                class="shrink-0 text-title leading-none px-1 {{ $starred ? 'text-amber' : 'text-text-dim hover:text-amber' }}"
                                aria-pressed="{{ $starred ? 'true' : 'false' }}"
                                aria-label="{{ $starred ? 'Remove' : 'Add' }} {{ $p['name'] ?? '' }} {{ $starred ? 'from' : 'to' }} my slip">{{ $starred ? '★' : '☆' }}</button>
                    </div>
                    <x-pick-insight :insight="$p['insight']" :sport="$sport" />
                </li>
            @endforeach
        </ol>

        @if ($total > $topN)
            <div class="text-center">
                <button type="button" wire:click="toggleShowAll"
                        class="text-nano font-semibold uppercase tracking-widest text-text-mid hover:text-text px-3 py-2">
                    {{ $showAll ? 'Show top '.$topN : 'Show all '.$total.' picks' }}
                </button>
            </div>
        @endif
    @endif

    <p class="text-nano text-text-dim px-1">
        Chances are the model's calibrated estimate, graded nightly. Star a pick to add it to My slip. For entertainment; bet responsibly.
    </p>
</section>
