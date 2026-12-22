@props([
    'insight' => [],
    'sport'   => 'NHL',
])

@php
    $prob     = (float) ($insight['prob'] ?? 0);
    $pct      = (int) round($prob * 100);
    $dots     = max(1, min(5, (int) ($insight['dots'] ?? 1)));
    $risk     = (string) ($insight['risk'] ?? 'SWING');
    $label    = $insight['label'] ?? null;
    $verdict  = $insight['verdict'] ?? null;
    $chips    = is_array($insight['chips'] ?? null) ? $insight['chips'] : [];
    $isNfl    = strtoupper((string) $sport) === 'NFL';

    [$hi, $mid] = $isNfl ? [0.50, 0.38] : [0.35, 0.25];
    $probTone = $prob >= $hi ? 'text-green' : ($prob >= $mid ? 'text-amber' : 'text-text');

    $labelClass = match ($label) {
        'LOCK'       => 'bg-green/20 text-green border-green/50 shadow-[0_0_12px_-6px_rgba(0,255,135,0.6)]',
        'CHALK'      => 'bg-amber/15 text-amber border-amber/40',
        'DARK HORSE' => 'bg-slate-mid text-text border-text-dim/50',
        default      => '',
    };
    $labelTitle = match ($label) {
        'LOCK'       => 'Highest chance on the slate with at least four signals agreeing',
        'CHALK'      => 'Highest chance on the slate; expect the public on him too',
        'DARK HORSE' => 'Outside the top 8 by chance, but more signals agree on him than almost anyone',
        default      => '',
    };
@endphp

<div class="mt-3 rounded-r10 border border-border-soft bg-slate-mid/30 px-3 py-2.5" aria-label="Pick insight">
    <div class="flex items-center justify-between gap-3">
        <div class="flex items-baseline gap-2 min-w-0">
            <span class="font-mono text-[28px] leading-none font-semibold tabular-nums {{ $probTone }}">{{ $pct }}%</span>
            <span class="text-nano uppercase tracking-widest text-text-dim">to score</span>
        </div>

        <div class="flex items-center gap-2 shrink-0">
            @if (($insight['leg'] ?? null) === 'BEST')
                <span class="inline-flex items-center px-1.5 py-0.5 rounded-r7 border border-green/40 text-green text-nano font-bold uppercase tracking-widest"
                      title="The pick to take from this game if you're building a one-leg-per-game parlay">Best leg</span>
            @endif
            @if ($label)
                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border text-nano font-bold uppercase tracking-widest {{ $labelClass }}"
                      title="{{ $labelTitle }}">{{ $label }}</span>
            @endif

            <span class="inline-flex items-center gap-0.5" title="{{ $dots }} of 5: how many independent signals agree" aria-label="Confidence {{ $dots }} of 5">
                @for ($i = 1; $i <= 5; $i++)
                    <span class="w-1.5 h-1.5 rounded-full {{ $i <= $dots ? 'bg-green' : 'bg-slate-edge' }}"></span>
                @endfor
            </span>

            <span class="inline-flex items-center px-1.5 py-0.5 rounded-r7 border text-nano font-semibold uppercase tracking-widest
                         {{ $risk === 'SAFE' ? 'text-green border-green/30 bg-green/10' : 'text-amber border-amber/30 bg-amber/10' }}"
                  title="{{ $insight['risk_why'] ?? '' }}">{{ $risk }}</span>
        </div>
    </div>

    @if ($verdict)
        <p class="mt-2 text-meta text-text-strong leading-snug">{{ $verdict }}</p>
    @endif

    @if ($chips !== [])
        <div class="mt-2 flex flex-wrap gap-1.5">
            @foreach ($chips as $chip)
                <span class="inline-flex items-center px-1.5 py-0.5 rounded-r7 border text-nano font-semibold uppercase tracking-widest
                             {{ ($chip['tone'] ?? 'good') === 'good' ? 'text-green border-green/30 bg-green/10' : 'text-red border-red/30 bg-red/10' }}">
                    {{ $chip['label'] }}
                </span>
            @endforeach
        </div>
    @endif

    <div class="mt-2 font-mono text-mono-xs text-text-dim tracking-[0.04em]">
        Fair <span class="text-text">{{ $insight['fair'] ?? '' }}</span>
        <span class="text-slate-edge" aria-hidden="true">&middot;</span>
        @if (! empty($insight['calibrated']))
            calibrated on {{ (int) ($insight['calib_n'] ?? 0) }} graded picks
        @else
            model estimate
        @endif
        @if (! empty($insight['learned_n']))
            <span class="text-slate-edge" aria-hidden="true">&middot;</span>
            weights learned from {{ number_format((int) $insight['learned_n']) }} games
        @endif
        <span class="text-slate-edge" aria-hidden="true">&middot;</span>
        beat this at your book
    </div>
</div>
