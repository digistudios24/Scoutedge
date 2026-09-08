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
                onclick="if (navigator.share) { navigator.share({title:'Today’s Card', url: window.location.href}) } else { navigator.clipboard.writeText(window.location.href) }"
                class="text-micro text-text-dim hover:text-text uppercase tracking-widest mt-1"
                aria-label="Share today's card"
            >
                Share
            </button>
        </div>
    </x-slot>

    @php
        $picks = $this->picks();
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
                The owner hasn't filed a high-confidence read today.
                Check back after the game slate.
            </p>
        </section>
    @else
        {{-- ---- PICKS LIST ----------------------------------------- --}}
        <section class="flex flex-col gap-3" aria-label="Today's picks">
            @foreach ($picks as $i => $pick)
                {{-- Map DTO → array with keys the flag-card pick-card
                     variant expects. observation_note carries the already-
                     redacted summary; team is stringly-typed, confidence
                     tier is fixed 'high' (subscribers only ever see HIGH).
                     Never pass the raw Flag model here. --}}
                <x-flag-card
                    wire:key="pick-{{ $i }}-{{ $pick->player }}"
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
            @endforeach
        </section>
    @endif

    <p class="text-nano font-mono uppercase tracking-widest text-text-dim mt-6 text-center">
        Card composed {{ $this->today() }} · ET. Refreshes each morning.
    </p>
</div>
