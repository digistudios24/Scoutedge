<div class="pt-2 md:pt-0 pb-24 px-4 md:px-0">

    {{-- Eyebrow + date --}}
    <div class="mb-1 font-mono text-[10px] text-text-dim tracking-[0.16em] uppercase">
        The Scouting Log · Results
    </div>
    <h1 class="text-[26px] md:text-[32px] font-semibold tracking-tight text-text">
        Yesterday
        <span class="ml-2 font-mono text-[14px] text-text-dim">{{ \Illuminate\Support\Carbon::parse($this->targetDate)->format('D, M j') }}</span>
    </h1>

    {{-- Sport toggle --}}
    <div class="mt-4 inline-flex items-center gap-1 rounded-r10 bg-slate-mid/60 border border-border-soft p-1">
        @foreach(['mlb' => 'MLB', 'nba' => 'NBA', 'nfl' => 'NFL', 'nhl' => 'NHL'] as $key => $label)
            <button
                type="button"
                wire:click="setSport('{{ $key }}')"
                @class([
                    'px-3 py-1.5 rounded-r7 text-mono-sm font-semibold tracking-widest uppercase transition-colors',
                    'bg-green/15 text-green shadow-[inset_0_0_0_1px_rgba(0,255,135,0.25)]' => $sport === $key,
                    'text-text-mid hover:text-text' => $sport !== $key,
                ])
            >
                {{ $label }}
            </button>
        @endforeach
    </div>

    {{-- Strike-rate summary --}}
    @php
        $stats = $this->stats;
        $seven = $this->rolling7dRate;
    @endphp
    <section class="mt-6 grid grid-cols-3 gap-2 sm:gap-3">
        <div class="rounded-r10 border border-border-soft bg-slate/50 px-4 py-3">
            <div class="text-nano uppercase tracking-widest text-text-dim">Hit</div>
            <div class="mt-1 font-mono text-mono-lg text-green">{{ $stats['hits'] }}</div>
            <div class="text-nano text-text-dim">of {{ $this->picks->count() }} picks</div>
        </div>
        <div class="rounded-r10 border border-border-soft bg-slate/50 px-4 py-3">
            <div class="text-nano uppercase tracking-widest text-text-dim">Strike Rate</div>
            <div class="mt-1 font-mono text-mono-lg {{ ($stats['rate'] ?? 0) >= 30 ? 'text-green' : 'text-text' }}">
                {{ $stats['rate'] !== null ? number_format($stats['rate'], 1).'%' : '—' }}
            </div>
            <div class="text-nano text-text-dim">
                @if($stats['pending'] > 0)
                    {{ $stats['pending'] }} pending
                @else
                    Yesterday
                @endif
            </div>
        </div>
        <div class="rounded-r10 border border-border-soft bg-slate/50 px-4 py-3">
            <div class="text-nano uppercase tracking-widest text-text-dim">7-Day Rate</div>
            <div class="mt-1 font-mono text-mono-lg text-text">
                {{ $seven !== null ? number_format($seven, 1).'%' : '—' }}
            </div>
            <div class="text-nano text-text-dim">Trailing week</div>
        </div>
    </section>

    {{-- Picks list --}}
    <section class="mt-6 space-y-2">
        @forelse($this->picks as $pick)
            @php
                // Rank styling — mirrors /today podium so the two pages
                // read as one system, not two.
                $isHit = $pick->hit === true;
                $isMiss = $pick->hit === false;
                $isPending = $pick->hit === null;

                $accent = $isHit ? 'border-green/40 bg-green/[0.04]'
                       : ($isMiss ? 'border-red/30 bg-red/[0.02]'
                       : 'border-border-soft bg-slate/40');
                $badge = $isHit ? ['bg-green/15 text-green border-green/30', 'HIT']
                       : ($isMiss ? ['bg-red/15 text-red border-red/30', 'MISS']
                       : ['bg-slate-mid/60 text-text-dim border-border-soft', 'PENDING']);

                // Stat line under the name when graded
                $extra = is_object($pick->extra_json) ? (array) $pick->extra_json : (is_array($pick->extra_json) ? $pick->extra_json : []);
                $statLine = null;
                if ($sport === 'mlb' && $isHit) {
                    $hr = (int) ($extra['hr'] ?? 0);
                    $rbi = (int) ($extra['rbi'] ?? 0);
                    $statLine = ($hr > 1 ? "{$hr} HR" : '1 HR').($rbi > 0 ? " · {$rbi} RBI" : '');
                } elseif ($sport === 'nfl' && $isHit) {
                    $tds = (int) ($extra['tds'] ?? 0);
                    $statLine = $tds > 1 ? "{$tds} TD" : '1 TD';
                } elseif ($sport === 'nhl' && $isHit) {
                    $goals = (int) ($extra['goals'] ?? 0);
                    $statLine = $goals > 1 ? "{$goals} G" : '1 G';
                } elseif ($sport === 'nba' && $isHit) {
                    // Grader stores `first_basket => true` + points
                    // scored on the opening make. Prefer the points
                    // detail when present; fall back to a plain label.
                    $pts = (int) ($extra['points'] ?? 0);
                    $statLine = $pts > 0 ? "First basket · {$pts} pts" : 'First basket';
                }
            @endphp

            <article class="flex items-center gap-3 rounded-r12 border {{ $accent }} px-3 py-2.5">
                {{-- Rank chip --}}
                <div class="shrink-0 w-8 h-8 rounded-full grid place-items-center
                            font-mono text-mono-sm font-semibold
                            {{ $pick->rank <= 3 ? 'bg-slate-mid text-text' : 'bg-slate-mid/50 text-text-mid' }}
                            border border-border-soft">
                    {{ str_pad((string) $pick->rank, 2, '0', STR_PAD_LEFT) }}
                </div>

                {{-- Identity --}}
                <div class="min-w-0 flex-1">
                    <div class="flex items-center gap-2 min-w-0">
                        <span class="truncate text-card font-semibold text-text">{{ $pick->name }}</span>
                        @if($pick->medal)
                            <x-pick-medal :type="$pick->medal" class="shrink-0" />
                        @endif
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5 text-nano uppercase tracking-widest">
                        @if($pick->team)
                            <span class="font-mono text-text-mid">{{ $pick->team }}</span>
                        @endif
                        @if($pick->position)
                            <span class="text-text-dim">· {{ $pick->position }}</span>
                        @endif
                        @if($pick->matchup)
                            <span class="text-text-dim">· {{ $pick->matchup }}</span>
                        @endif
                        @if(is_numeric($pick->team_implied))
                            <span class="text-text-dim">· <span class="font-mono">{{ number_format((float) $pick->team_implied, 1) }}</span> imp</span>
                        @endif
                    </div>
                    @if($statLine)
                        <div class="mt-1 font-mono text-mono-sm text-green">{{ $statLine }}</div>
                    @endif
                </div>

                {{-- Score + status --}}
                <div class="shrink-0 text-right">
                    @if(is_numeric($pick->score))
                        <div class="font-mono text-mono-lg text-text leading-none">{{ (int) $pick->score }}</div>
                        <div class="text-nano uppercase tracking-widest text-text-dim mt-0.5">{{ strtoupper((string) ($pick->tier ?? '')) }}</div>
                    @endif
                    <div class="mt-1 inline-flex items-center px-2 py-0.5 rounded-r7 border text-nano font-semibold uppercase tracking-widest {{ $badge[0] }}">
                        {{ $badge[1] }}
                    </div>
                </div>
            </article>
        @empty
            <div class="rounded-r12 border border-border-soft bg-slate/40 px-4 py-10 text-center">
                <div class="text-text-mid text-card">No snapshot for yesterday.</div>
                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">
                    The nightly snapshot runs after games finish. Check back tomorrow.
                </div>
            </div>
        @endforelse
    </section>

</div>
