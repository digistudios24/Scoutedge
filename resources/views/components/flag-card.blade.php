@props([
    'flag',                     // Flag Eloquent model OR array
    'variant' => 'in-window',   // urgent | urgent-secondary | in-window | decided | pick-card
    'showActions' => true,       // Hit/Miss buttons (only relevant for urgent + verdict=null)
])

@php
    // --- Normalize $flag into a plain array we can read consistently -----------
    $get = function (string $key, $default = null) use ($flag) {
        if (is_array($flag)) return $flag[$key] ?? $default;
        if (is_object($flag)) return $flag->{$key} ?? $default;
        return $default;
    };

    // Coerce backed-enum instances (from Eloquent-cast Flag models) to string —
    // Blade helpers like strtoupper() throw TypeError on enum instances.
    $enumVal = fn ($v) => $v instanceof \BackedEnum ? $v->value : $v;

    $playerName   = $get('player_name', '—');
    $team         = $get('team', '');
    $position     = $get('position', '');
    $sport        = (string) $enumVal($get('sport', ''));
    $observation  = (string) $get('observation_note', '');
    $tier         = $enumVal($get('confidence_tier', 'medium'));  // high|medium|watch
    $window       = (int)    $get('conversion_window_days', 0);
    $closesAt     = $get('window_closes_at', null);
    $verdict      = $enumVal($get('verdict', null));              // hit|miss|expired|null

    // --- Days-remaining math (safe on strings / DateTime / Carbon) -------------
    $daysLeft = null;
    if ($closesAt) {
        try {
            $closes = $closesAt instanceof \DateTimeInterface
                ? $closesAt
                : new \DateTime((string) $closesAt);
            $today  = new \DateTime('today');
            // Diff in whole days, signed (positive when closes is in the future).
            $diff = (int) $today->diff($closes)->format('%r%a');
            $daysLeft = max(0, $diff);
        } catch (\Throwable $e) {
            $daysLeft = null;
        }
    }

    $closesTonight = ($daysLeft === 0);

    // --- Team-tag string ("HOU · RF") ------------------------------------------
    $teamTag = trim($team . ($team && $position ? ' · ' : '') . $position);

    // --- Team-dot tier color: mirror the confidence tier -----------------------
    $tierBgMap = [
        'high'   => 'bg-green',
        'medium' => 'bg-amber',
        'watch'  => 'bg-watch',
    ];
    $tierTextMap = [
        'high'   => 'text-green',
        'medium' => 'text-amber',
        'watch'  => 'text-watch',
    ];

    // --- Pick-card observation redaction (paywall integrity, THREAT-MODEL) -----
    $pickSummary = (function () use ($observation) {
        $text = trim(strip_tags($observation));
        if ($text === '') return 'Reasoning gated. Subscribe to unlock.';
        // Take first sentence-ish, cap at 60 chars.
        $first = preg_split('/(?<=[.!?])\s+/', $text, 2)[0] ?? $text;
        if (mb_strlen($first) > 60) {
            $first = rtrim(mb_substr($first, 0, 57)) . '…';
        }
        return $first;
    })();

    $isDecided = in_array($verdict, ['hit', 'miss', 'expired'], true);
@endphp

{{-- =========================================================================
     VARIANT: URGENT (featured amber-bordered card, Hit/Miss actions)
     ========================================================================= --}}
@if($variant === 'urgent')
    <article
        {{ $attributes->merge([
            'class' => 'relative overflow-hidden rounded-r14 p-4 border '
                     . ($verdict === 'miss' ? 'opacity-60 ' : '')
                     . 'border-amber/25',
        ]) }}
        style="background: linear-gradient(180deg, #1E1810 0%, #141928 100%);"
    >
        <div class="absolute top-0 left-0 h-full bg-amber" style="width: 3px;"></div>

        <div class="flex justify-between items-start mb-2.5">
            <div>
                <div class="flex items-baseline gap-2">
                    <div class="text-card-lg text-text">{{ $playerName }}</div>
                    @if($teamTag)
                        <x-mono-number size="xs" color="watch">{{ $teamTag }}</x-mono-number>
                    @endif
                </div>
                <div class="flex items-center gap-1.5 mt-0.5">
                    <x-tier-dot :tier="$tier" :srLabel="false" size="5" />
                    <span class="text-micro text-text-mid font-medium">
                        {{ $sport ? strtoupper($sport) . ' · ' : '' }}Read
                    </span>
                </div>
            </div>
            <div class="text-right">
                @if($isDecided)
                    <x-flag-card.verdict-badge :verdict="$verdict" />
                @elseif($daysLeft !== null)
                    <x-mono-number size="2xl" color="amber" class="leading-none">
                        {{ $daysLeft }}d
                    </x-mono-number>
                    <div class="text-nano uppercase text-amber mt-1">
                        {{ $closesTonight ? 'Closes tonight' : 'Left' }}
                    </div>
                @endif
            </div>
        </div>

        @if($observation)
            <div class="text-body text-text-strong leading-normal mb-3.5">
                {{ $observation }}
            </div>
        @endif

        @if($showActions && !$isDecided)
            <div class="grid grid-cols-2 gap-2">
                <button
                    type="button"
                    class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-green border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                    style="background: rgba(0,255,135,0.10); border-color: rgba(0,255,135,0.30);"
                    aria-label="Mark as hit"
                >
                    <span aria-hidden="true">✓</span> Hit
                </button>
                <button
                    type="button"
                    class="py-2.5 rounded-r10 text-meta font-bold uppercase tracking-widest text-red border focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-red"
                    style="background: rgba(255,92,92,0.05); border-color: rgba(255,92,92,0.25);"
                    aria-label="Mark as miss"
                >
                    <span aria-hidden="true">✕</span> Miss
                </button>
            </div>
        @endif
    </article>

{{-- =========================================================================
     VARIANT: URGENT-SECONDARY (single row, faded amber stripe)
     ========================================================================= --}}
@elseif($variant === 'urgent-secondary')
    <article
        {{ $attributes->merge(['class' => 'relative bg-slate rounded-r14 px-4 py-3.5 border border-amber/15']) }}
    >
        <div
            class="absolute top-0 left-0 h-full bg-amber/60"
            style="width: 3px; border-radius: 14px 0 0 14px;"
            aria-hidden="true"
        ></div>
        <div class="flex justify-between items-center">
            <div class="flex-1 min-w-0">
                <div class="flex items-baseline gap-2 mb-1">
                    <div class="text-card text-text">{{ $playerName }}</div>
                    @if($teamTag)
                        <x-mono-number size="xs" color="watch">{{ $teamTag }}</x-mono-number>
                    @endif
                </div>
                @if($observation)
                    <div class="text-meta text-text-mid line-clamp-2 leading-snug">
                        {{ $observation }}
                    </div>
                @endif
            </div>
            <div class="text-right ml-3 shrink-0">
                @if($isDecided)
                    <x-flag-card.verdict-badge :verdict="$verdict" />
                @elseif($daysLeft !== null)
                    <div
                        class="font-mono text-[17px] font-semibold text-amber leading-none @if($closesTonight) animate-pulse-dot motion-reduce:animate-none @endif"
                    >{{ $daysLeft }}d</div>
                @endif
            </div>
        </div>
    </article>

{{-- =========================================================================
     VARIANT: IN-WINDOW (regular slate card)
     ========================================================================= --}}
@elseif($variant === 'in-window')
    <article
        {{ $attributes->merge(['class' => 'bg-slate rounded-r12 px-4 py-3.5 border border-border']) }}
    >
        <div class="flex justify-between items-center">
            <div class="flex-1 min-w-0">
                <div class="flex items-baseline gap-2 mb-1">
                    <x-tier-dot :tier="$tier" size="5" :srLabel="false" />
                    <div class="text-card text-text">{{ $playerName }}</div>
                    @if($team)
                        <x-mono-number size="xs" color="watch">{{ $team }}</x-mono-number>
                    @endif
                </div>
                @if($observation)
                    <div class="text-meta text-text-mid line-clamp-2 leading-snug">
                        {{ $observation }}
                    </div>
                @endif
            </div>
            <div class="text-right ml-3 shrink-0">
                @if($daysLeft !== null)
                    <div class="font-mono text-[17px] font-semibold text-text leading-none">
                        {{ $daysLeft }}d
                    </div>
                    <div class="text-nano uppercase text-text-dim mt-0.5">Left</div>
                @endif
            </div>
        </div>
    </article>

{{-- =========================================================================
     VARIANT: DECIDED (dimmed slate card with verdict badge)
     ========================================================================= --}}
@elseif($variant === 'decided')
    @php
        $decidedOpacity = $verdict === 'miss' ? 'opacity-60' : '';
    @endphp
    <article
        {{ $attributes->merge(['class' => "bg-slate rounded-r12 px-4 py-3.5 border border-border $decidedOpacity"]) }}
    >
        <div class="flex justify-between items-center">
            <div class="flex-1 min-w-0">
                <div class="flex items-baseline gap-2 mb-1">
                    <x-tier-dot :tier="$tier" size="5" :srLabel="false" />
                    <div class="text-card text-text">{{ $playerName }}</div>
                    @if($team)
                        <x-mono-number size="xs" color="watch">{{ $team }}</x-mono-number>
                    @endif
                </div>
                @if($observation)
                    <div class="text-meta text-text-mid line-clamp-2 leading-snug">
                        {{ $observation }}
                    </div>
                @endif
            </div>
            <div class="text-right ml-3 shrink-0">
                <x-flag-card.verdict-badge :verdict="$verdict" />
            </div>
        </div>
    </article>

{{-- =========================================================================
     VARIANT: PICK-CARD (subscriber feature card — redacted reasoning)
     ========================================================================= --}}
@elseif($variant === 'pick-card')
    <article
        {{ $attributes->merge(['class' => 'relative overflow-hidden bg-slate rounded-r14 p-5 border border-green/15']) }}
    >
        <div class="absolute top-0 left-0 h-full bg-green" style="width: 3px;" aria-hidden="true"></div>
        <div
            class="pointer-events-none absolute -top-8 -right-8"
            style="width: 160px; height: 160px; background: radial-gradient(circle, rgba(0,255,135,0.10) 0%, transparent 70%);"
            aria-hidden="true"
        ></div>

        <div class="relative">
            <div class="flex justify-between items-start mb-3">
                <div>
                    <x-eyebrow color="green">Today's Pick</x-eyebrow>
                    <div class="flex items-baseline gap-2 mt-1">
                        <div class="text-card-lg text-text">{{ $playerName }}</div>
                        @if($teamTag)
                            <x-mono-number size="xs" color="watch">{{ $teamTag }}</x-mono-number>
                        @endif
                    </div>
                    <div class="flex items-center gap-1.5 mt-0.5">
                        <x-tier-dot tier="high" glow :srLabel="false" size="5" />
                        <span class="text-micro text-green font-medium uppercase">High confidence</span>
                    </div>
                </div>
                @if($daysLeft !== null)
                    <div class="text-right">
                        <x-mono-number size="2xl" color="green" class="leading-none">
                            {{ $window }}d
                        </x-mono-number>
                        <div class="text-nano uppercase text-text-dim mt-1">Window</div>
                    </div>
                @endif
            </div>

            {{-- Redacted summary — do NOT expose full reasoning (paywall integrity). --}}
            <div class="text-body text-text-strong leading-normal">
                {{ $pickSummary }}
            </div>
        </div>
    </article>

@endif
