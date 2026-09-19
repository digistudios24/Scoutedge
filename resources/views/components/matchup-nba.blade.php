@props([
    'ctx' => null, // App\Dtos\NbaMatchupContext | null
])

@php
    // ---- Normalize ------------------------------------------------------------
    $has = $ctx !== null;
    $opp        = $has ? $ctx->opponent_team_abbr    : null;
    $dvp        = $has ? $ctx->opponent_dvp_at_pos   : null;
    $pace       = $has ? $ctx->opponent_pace         : null;
    $leagueAvg  = $has ? $ctx->league_avg_pace       : null;
    $restDays   = $has ? $ctx->rest_days             : null;
    $b2b        = $has ? $ctx->back_to_back          : null;
    $offInjury  = $has ? $ctx->off_injury            : null;

    // League-avg fallback for the "vs league" DvP delta. Kept as a display-only
    // baseline so an empty preseason payload still shows a directional read
    // rather than a bare number. Sourced from prior-season league averages
    // and rounded — a couple of points either way doesn't change the arrow.
    $DVP_FALLBACK_AVG = 114.5;   // points allowed per game, league-wide
    $PACE_FALLBACK_AVG = 99.0;   // possessions per 48 min, league-wide

    $dvpBase  = $DVP_FALLBACK_AVG;
    $paceBase = $leagueAvg ?? $PACE_FALLBACK_AVG;

    // ---- Rest-days pill palette ----------------------------------------------
    // red: back-to-back. amber: 1 day off (normal). green: 2+ days (rested).
    // Neutral only when we truly can't tell (no prior game on the schedule).
    if ($b2b === true) {
        $restBg = 'bg-red/15';
        $restBorder = 'border-red/25';
        $restText = 'text-red';
        $restLabel = 'B2B';
    } elseif ($restDays === null) {
        $restBg = 'bg-slate-mid';
        $restBorder = 'border-border';
        $restText = 'text-text-mid';
        $restLabel = '—';
    } elseif ($restDays >= 2) {
        $restBg = 'bg-green-glow';
        $restBorder = 'border-green/25';
        $restText = 'text-green';
        $restLabel = $restDays.'d';
    } elseif ($restDays === 1) {
        $restBg = 'bg-amber/10';
        $restBorder = 'border-amber/25';
        $restText = 'text-amber';
        $restLabel = '1d';
    } else {
        $restBg = 'bg-slate-mid';
        $restBorder = 'border-border';
        $restText = 'text-text-mid';
        $restLabel = $restDays.'d';
    }

    // ---- DvP arrow direction --------------------------------------------------
    // Higher opp PPG allowed = weaker defense = good for scorer. Green up.
    $dvpDelta = ($dvp !== null) ? $dvp - $dvpBase : null;
    if ($dvpDelta === null) {
        $dvpArrow = null;  $dvpArrowText = 'text-text-mid';
    } elseif ($dvpDelta >= 1.5) {
        $dvpArrow = '▲';   $dvpArrowText = 'text-green';
    } elseif ($dvpDelta <= -1.5) {
        $dvpArrow = '▼';   $dvpArrowText = 'text-red';
    } else {
        $dvpArrow = '◆';   $dvpArrowText = 'text-text-mid';
    }

    // ---- Pace arrow direction ------------------------------------------------
    $paceDelta = ($pace !== null) ? $pace - $paceBase : null;
    if ($paceDelta === null) {
        $paceArrow = null; $paceArrowText = 'text-text-mid'; $paceLabel = '—';
    } elseif ($paceDelta >= 1.5) {
        $paceArrow = '▲';  $paceArrowText = 'text-green';    $paceLabel = 'Fast';
    } elseif ($paceDelta <= -1.5) {
        $paceArrow = '▼';  $paceArrowText = 'text-amber';    $paceLabel = 'Slow';
    } else {
        $paceArrow = '◆';  $paceArrowText = 'text-text-mid'; $paceLabel = 'Avg';
    }

    // Compact number formatters — avoid printing "0" when we mean "unknown".
    $fmt1 = fn ($v) => is_numeric($v) ? number_format((float) $v, 1, '.', '') : '—';
    $signed = fn ($v) => is_numeric($v)
        ? ($v >= 0 ? '+' : '').number_format((float) $v, 1, '.', '')
        : '';

    // Panel is populated when at least one substantive field is non-null.
    $hasSignal = $has && (
        $opp !== null || $dvp !== null || $pace !== null
        || $restDays !== null || $b2b !== null || $offInjury !== null
    );
@endphp

<section
    {{ $attributes->merge([
        'class' => 'relative overflow-hidden rounded-r12 border border-border bg-slate p-4',
        'aria-labelledby' => 'matchup-nba-heading',
    ]) }}
>
    {{-- Accent stripe — muted so the matchup card doesn't compete with
         the flag-card's amber/green stripes above/below it in the form. --}}
    <div
        class="absolute top-0 left-0 h-full"
        style="width: 3px; background: linear-gradient(180deg, #6B7A99 0%, rgba(107,122,153,0.15) 100%);"
        aria-hidden="true"
    ></div>

    <header class="flex items-baseline justify-between mb-3">
        <div class="flex items-baseline gap-2">
            <h3 id="matchup-nba-heading" class="text-eyebrow uppercase text-text-mid">
                Matchup
            </h3>
            @if($opp)
                <span class="text-card text-text">vs {{ $opp }}</span>
            @endif
        </div>

        <div
            class="inline-flex items-center gap-1.5 rounded-r8 border px-2 py-0.5 {{ $restBg }} {{ $restBorder }}"
            aria-label="Rest: {{ $b2b === true ? 'back-to-back' : ($restDays !== null ? $restDays.' days off' : 'unknown') }}"
        >
            <span aria-hidden="true" class="inline-block h-1.5 w-1.5 rounded-full {{ str_replace(['bg-red/15','bg-amber/10','bg-green-glow','bg-slate-mid'], ['bg-red','bg-amber','bg-green','bg-text-dim'], $restBg) }}"></span>
            <span class="font-mono text-mono-xs {{ $restText }}">{{ $restLabel }}</span>
        </div>
    </header>

    @if($hasSignal)
        <div class="grid grid-cols-2 gap-2.5">
            {{-- DvP tile ------------------------------------------------- --}}
            <div class="rounded-r10 border border-border bg-slate-mid px-3 py-2.5">
                <div class="text-nano uppercase text-text-dim" title="Defense vs Position — points allowed by opponent to this position, per game">Defense vs Pos</div>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="font-mono text-mono-lg text-text">{{ $fmt1($dvp) }}</span>
                    @if($dvpArrow)
                        <span class="font-mono text-mono-sm {{ $dvpArrowText }}" aria-hidden="true">{{ $dvpArrow }}</span>
                    @endif
                </div>
                <div class="text-nano text-text-mid mt-0.5">
                    @if($dvpDelta !== null)
                        {{ $signed($dvpDelta) }} vs {{ $fmt1($dvpBase) }} lg
                    @else
                        vs {{ $fmt1($dvpBase) }} lg avg
                    @endif
                </div>
            </div>

            {{-- Pace tile ------------------------------------------------ --}}
            <div class="rounded-r10 border border-border bg-slate-mid px-3 py-2.5">
                <div class="text-nano uppercase text-text-dim">Pace</div>
                <div class="mt-1 flex items-baseline gap-1.5">
                    <span class="font-mono text-mono-lg text-text">{{ $fmt1($pace) }}</span>
                    @if($paceArrow)
                        <span class="font-mono text-mono-sm {{ $paceArrowText }}" aria-hidden="true">{{ $paceArrow }}</span>
                    @endif
                </div>
                <div class="text-nano text-text-mid mt-0.5">
                    @if($paceDelta !== null)
                        {{ $paceLabel }} · {{ $signed($paceDelta) }} vs lg
                    @else
                        vs {{ $fmt1($paceBase) }} lg avg
                    @endif
                </div>
            </div>
        </div>

        {{-- Secondary chips — only render when we have something to say. --}}
        @if($b2b === true || $offInjury === true)
            <div class="mt-2.5 flex flex-wrap gap-1.5">
                @if($b2b === true)
                    <span class="inline-flex items-center gap-1 rounded-r7 border border-red/25 bg-red/10 px-2 py-0.5 text-nano uppercase text-red">
                        <span aria-hidden="true">◐</span> Back-to-back
                    </span>
                @endif
                @if($offInjury === true)
                    <span class="inline-flex items-center gap-1 rounded-r7 border border-amber/25 bg-amber/10 px-2 py-0.5 text-nano uppercase text-amber">
                        <span aria-hidden="true">✚</span> Off injury
                    </span>
                @endif
            </div>
        @endif
    @else
        {{-- Empty state — preseason, off day, or no data at all. --}}
        <div class="rounded-r10 border border-dashed border-border-soft bg-slate-mid/40 px-3 py-4 text-center">
            <div class="text-meta text-text-mid">No game context yet</div>
            <div class="text-nano text-text-dim mt-1 uppercase">Preseason or off day</div>
        </div>
    @endif

    <footer class="mt-2.5 flex items-center justify-between text-nano text-text-dim uppercase">
        <span>Source · ESPN</span>
        <span>Cached 6h</span>
    </footer>
</section>
