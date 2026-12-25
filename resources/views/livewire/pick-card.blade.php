<div>
    <x-slot name="header">
        <div class="flex items-start justify-between">
            <div>
                <x-eyebrow color="green">Today's Card</x-eyebrow>
                <h1 class="text-title text-text mt-1">
                    {{ $this->today() }}
                </h1>
            </div>
            <button
                type="button"
                onclick="if (navigator.share) { navigator.share({title:'Today\'s Card', url: window.location.href}) } else { navigator.clipboard.writeText(window.location.href) }"
                class="text-micro text-text-dim hover:text-text uppercase tracking-widest mt-1"
                aria-label="Share today's card"
            >
                Share
            </button>
        </div>
    </x-slot>

    @php
        $picks = $this->picks();

        // ---- Formatters --------------------------------------------------
        // Odds pill: American odds render with an explicit sign. The +ve
        // path is green (favorable payout), -ve is red (chalk). Null / any
        // non-integer collapses to em-dash, NEVER "0" or "".
        $formatOdds = function ($odds): array {
            if (! is_int($odds)) {
                return ['label' => ', ', 'color' => 'text-dim'];
            }
            return [
                'label' => ($odds > 0 ? '+' : '') . $odds,
                'color' => $odds > 0 ? 'green' : 'red',
            ];
        };

        // Score badge: aligned == total → green (all-in), 3-4 aligned →
        // amber, anything below → watch. Zero-total collapses to dim dash.
        $scoreColor = function (int $aligned, int $total): string {
            if ($total <= 0) return 'text-dim';
            if ($aligned >= $total) return 'green';
            if ($aligned >= 3) return 'amber';
            return 'watch';
        };
    @endphp

    @if (count($picks) === 0)
        {{-- ---- EMPTY STATE ---------------------------------------- --}}
        <section
            class="bg-slate rounded-r14 p-6 text-center border border-border"
            aria-live="polite"
        >
            <div
                class="mx-auto mb-3 rounded-full bg-navy border border-border flex items-center justify-center"
                style="width: 44px; height: 44px;"
                aria-hidden="true"
            >
                <span class="block rounded-full bg-text-dim" style="width: 8px; height: 8px;"></span>
            </div>
            <x-eyebrow color="dim">No card today</x-eyebrow>
            <p class="text-body text-text-mid leading-normal mt-2 max-w-sm mx-auto">
                No hand-picked read filed yet today.
                The model's picks for every game are below.
            </p>
        </section>
    @else
        {{-- ---- PICKS LIST ----------------------------------------- --}}
        <section class="flex flex-col gap-3" aria-label="Today's picks">
            @foreach ($picks as $i => $pick)
                @php
                    $odds  = $formatOdds($pick->oddsAtFlag);
                    $score = $scoreColor($pick->factorsAligned, $pick->factorsTotal);
                    $hasScore = $pick->factorsTotal > 0;
                @endphp

                {{-- Wrapper carries the score/odds/chip badges so we don't
                     need a new flag-card slot. flag-card stays subscriber-
                     safe because we still pass the redacted DTO fields only
                     (never raw sport_data, observation_note, or tier). --}}
                <div wire:key="pick-{{ $i }}-{{ $pick->player }}" class="relative">
                    <x-flag-card
                        :flag="[
                            'player_name'            => $pick->player,
                            'team'                   => $pick->team,
                            'position'               => '',
                            'sport'                  => $pick->sport,
                            'observation_note'       => $pick->summary,
                            'confidence_tier'        => 'high',
                            'conversion_window_days' => 0,
                            'window_closes_at'       => null,
                            'verdict'                => null,
                        ]"
                        variant="pick-card"
                    />

                    {{-- Odds pill, sits above the flag-card's own gradient
                         glow at top-right. --}}
                    <div
                        class="absolute top-3 right-4 flex items-center gap-1.5 px-2 py-0.5 rounded-r7 bg-slate-mid border border-border-soft"
                        aria-label="American odds at flag time"
                    >
                        <span class="text-nano uppercase tracking-widest text-text-dim">Odds</span>
                        <x-mono-number size="md" :color="$odds['color']">{{ $odds['label'] }}</x-mono-number>
                    </div>

                    {{-- Matchup score + factor chips row --}}
                    <div class="mt-2 flex items-start justify-between gap-3 px-5 pb-4">
                        <div class="flex flex-wrap gap-1.5 flex-1 min-w-0" aria-label="Aligned factors">
                            @forelse ($pick->factorLabels as $label)
                                <span class="rounded-r7 bg-slate-mid border border-border-soft text-text-mid font-medium text-nano px-2 py-1">
                                    {{ $label }}
                                </span>
                            @empty
                                <span class="text-nano uppercase tracking-widest text-text-dim">
                                    No factor tags
                                </span>
                            @endforelse
                        </div>

                        <div class="text-right shrink-0" aria-label="Matchup score">
                            @if ($hasScore)
                                <x-mono-number size="lg" :color="$score" class="leading-none">
                                    {{ $pick->factorsAligned }}/{{ $pick->factorsTotal }}
                                </x-mono-number>
                                <div class="text-nano uppercase text-text-dim mt-1">Aligned</div>
                            @else
                                <x-mono-number size="lg" color="text-dim" class="leading-none">, </x-mono-number>
                                <div class="text-nano uppercase text-text-dim mt-1">Aligned</div>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </section>
    @endif

    <livewire:subscriber-slate />

    <p class="text-nano font-mono uppercase tracking-widest text-text-dim mt-6 text-center">
        Card composed {{ $this->today() }} · ET. Refreshes each morning.
    </p>
</div>
