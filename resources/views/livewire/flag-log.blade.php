{{--
    FlagLog — 30-second flag entry form (amended 2026-09-11).

    Serves TWO modes off the same component:
      · CREATE — /flags/new     (title "File a read.", CTA "File Flag")
      · EDIT   — /flags/{flag}/edit (title "Edit read.", CTA "Save Changes")

    SSOT amendments reflected here:
      · window is {1, 2} only — no 3-day button.
      · observation_note is REQUIRED.
      · confidence tier is DERIVED from the sport-specific factor toggles;
        the tier row is read-only + labelled auto.
      · new odds row: odds_at_flag (required), odds_at_close (optional).
--}}
@php
    $sportValue = $this->sport->value;
    $tierValue = $this->confidence_tier->value;
    $window = $this->conversion_window_days;
    $isEdit = $this->isEditMode;

    $count = $this->noteCharCount;
    $counterColor = $count >= 200
        ? 'text-red'
        : ($count >= 180 ? 'text-amber' : 'text-slate-edge');

    $aligned = $this->factorsAligned;
    $total = $this->factorsTotal;

    $tierMeta = [
        'high'   => ['label' => 'High',   'sub' => 'TIER 3'],
        'medium' => ['label' => 'Medium', 'sub' => 'TIER 2'],
        'watch'  => ['label' => 'Watch',  'sub' => 'TIER 1'],
    ];

    $meta = trim($this->team);
    if (trim((string) $this->position) !== '') {
        $meta = $meta === ''
            ? trim((string) $this->position)
            : $meta . ' · ' . trim((string) $this->position);
    }

    $factors = $this->factorKeys();
@endphp

<div class="min-h-screen pb-[calc(9rem+env(safe-area-inset-bottom))] md:pb-24">
    {{-- Header ----------------------------------------------------- --}}
    <div class="px-6 pt-6 pb-5">
        <div class="flex justify-between items-start mb-5">
            <div>
                <x-eyebrow color="green" class="mb-1">
                    {{ $isEdit ? 'Edit Flag' : 'New Flag' }}
                </x-eyebrow>
                <h1 class="text-title text-text m-0">
                    {{ $isEdit ? 'Edit read.' : 'File a read.' }}
                </h1>
            </div>
            <a
                href="{{ route('flags.index') }}"
                wire:navigate
                aria-label="Cancel"
                class="w-8 h-8 rounded-r8 border border-border-soft bg-transparent text-text-mid text-lg flex items-center justify-center hover:text-text transition-colors"
            >
                <span aria-hidden="true">&times;</span>
            </a>
        </div>

        <div class="flex items-center gap-2 text-micro text-text-dim">
            <span class="inline-block w-1.5 h-1.5 rounded-full bg-green" aria-hidden="true"></span>
            <span class="uppercase font-medium">{{ $this->nowLabel }}</span>
        </div>
    </div>

    {{-- Form -------------------------------------------------------- --}}
    <form wire:submit.prevent="save" class="px-6 space-y-6">

        {{-- 1. Sport segmented control --------------------------- --}}
        <div>
            <x-eyebrow class="mb-2.5">Sport</x-eyebrow>
            <div
                class="grid grid-cols-3 gap-1.5 p-1 bg-slate rounded-r10 border border-border"
                role="radiogroup"
                aria-label="Sport"
            >
                @foreach (array_filter(\App\Enums\Sport::cases(), fn($s) => $s->value !== 'NBA') as $s)
                    @php $active = $sportValue === $s->value; @endphp
                    <button
                        type="button"
                        wire:click="$set('sport', '{{ $s->value }}')"
                        role="radio"
                        aria-checked="{{ $active ? 'true' : 'false' }}"
                        class="py-2.5 rounded-r7 text-[13px] tracking-[0.02em] transition-all duration-150
                            @if($active) bg-green text-canvas font-semibold shadow-glow-high
                            @else bg-transparent text-text-mid font-medium hover:text-text
                            @endif"
                    >
                        {{ $s->value }}
                    </button>
                @endforeach
            </div>
            @error('sport')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
        </div>

        {{-- 2a. Weather readout (MLB only, when a reading is loaded) --}}
        @if ($sportValue === 'MLB' && $this->weather !== null)
            @php
                $w = $this->weather;
                $blowingOut = (bool) ($w['blowing_out'] ?? false);
            @endphp
            <div
                class="flex items-center justify-between gap-3 px-3.5 py-3 bg-slate
                    border border-border-soft rounded-r10"
                role="status"
                aria-label="Ballpark weather"
                wire:key="weather-card"
            >
                <div class="flex items-center gap-3">
                    <span class="font-mono text-mono-md text-text leading-none">
                        {{ number_format((float) $w['temperature_f'], 0) }}&deg;F
                    </span>
                    <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                    <span class="text-[13px] text-text-mid">
                        Wind
                        <span class="font-mono text-mono-sm text-text">
                            {{ number_format((float) $w['wind_speed_mph'], 0) }} mph
                        </span>
                        <span class="font-mono text-mono-xs text-text-dim tracking-[0.06em] ml-1">
                            {{ $w['compass'] ?? '' }}
                        </span>
                    </span>
                </div>
                <div class="flex items-center gap-2">
                    <span class="font-mono text-mono-xs uppercase tracking-widest
                        @if($blowingOut) text-green @else text-text-dim @endif">
                        {{ $blowingOut ? 'blowing OUT' : 'blowing IN' }}
                    </span>
                    @if ($this->weatherAutoFilled)
                        <span class="text-slate-edge" aria-hidden="true">&middot;</span>
                        <span class="text-nano uppercase text-text-dim tracking-widest">
                            auto-filled
                        </span>
                    @endif
                </div>
            </div>
        @endif

        {{-- 2. Sport-specific factor panel ------------------------ --}}
        <div>
            <div class="flex justify-between items-center mb-2.5">
                <x-eyebrow>Factors</x-eyebrow>
                <div class="flex items-center gap-2">
                    <span class="font-mono text-mono-lg text-text leading-none">
                        {{ $aligned }} / {{ $total }}
                    </span>
                    <span class="text-nano uppercase text-text-dim tracking-widest">factors</span>
                    <span class="text-slate-edge" aria-hidden="true">·</span>
                    <span class="font-mono text-mono-xs uppercase tracking-widest
                        @if($tierValue === 'high') text-green
                        @elseif($tierValue === 'medium') text-amber
                        @else text-watch
                        @endif">
                        {{ $tierMeta[$tierValue]['sub'] }}
                    </span>
                </div>
            </div>

            <div class="grid grid-cols-2 gap-2" role="group" aria-label="Sport-specific factors">
                @foreach ($factors as $f)
                    @php $on = (bool) ($this->sport_data[$f['key']] ?? false); @endphp
                    <button
                        type="button"
                        wire:key="factor-{{ $sportValue }}-{{ $f['key'] }}"
                        wire:click="toggleFactor('{{ $f['key'] }}')"
                        aria-pressed="{{ $on ? 'true' : 'false' }}"
                        aria-describedby="factor-hint-{{ $f['key'] }}"
                        class="flex items-start justify-between gap-2 px-3 py-2.5
                            rounded-r10 border text-left transition-all duration-150
                            @if($on) bg-green/[0.08] border-green
                            @else bg-slate border-border-soft hover:border-border-soft/80
                            @endif"
                    >
                        <span class="flex-1 min-w-0">
                            <span class="block text-[12px] font-medium leading-tight
                                @if($on) text-text @else text-text-mid @endif">
                                {{ $f['label'] }}
                            </span>
                            @if(!empty($f['hint']))
                                <span
                                    id="factor-hint-{{ $f['key'] }}"
                                    class="block text-[10px] leading-snug mt-1
                                        @if($on) text-text-mid @else text-text-dim @endif"
                                >
                                    {{ $f['hint'] }}
                                </span>
                            @endif
                        </span>
                        <span
                            aria-hidden="true"
                            class="flex-none w-5 h-5 rounded-full flex items-center justify-center text-[11px] font-bold border
                                @if($on) bg-green text-canvas border-green
                                @else bg-transparent text-text-dim border-border-soft
                                @endif"
                        >
                            @if($on)
                                &check;
                            @else
                                &nbsp;
                            @endif
                        </span>
                    </button>
                @endforeach
            </div>
        </div>

        {{-- 2b. Analytics (probability / matchup / historical baseline) -
             Additive read-only cards. Each sub-card only renders when
             the sibling service returned a non-null value — a fully
             empty section collapses so the form is never padded with
             blank chrome. Rendered between Factors and Player so the
             score sits next to the toggles that drive it. --}}
        @php
            $probability = $this->probability;
            $matchupCtx  = $this->matchupContext;
            $baseline    = $this->historicalBaseline;

            $hasProb    = $probability !== null && $probability->score !== null;
            $hasMatchup = $matchupCtx !== null;
            $hasBase    = $baseline !== null;

            $matchupComponent = 'matchup-' . strtolower($sportValue);
        @endphp

        @if ($hasProb || $hasMatchup || $hasBase)
            <div
                x-data="{ showBreakdown: false }"
                role="region"
                aria-label="Analytics"
                class="space-y-2"
                wire:key="analytics-panel-{{ $sportValue }}"
            >
                <div class="flex justify-between items-baseline">
                    <x-eyebrow>Analytics</x-eyebrow>
                    <span class="text-nano uppercase text-text-dim tracking-widest">
                        Live from factors
                    </span>
                </div>

                {{-- Model probability card ------------------------------ --}}
                @if ($hasProb)
                    @php
                        $pct = (int) round(($probability->score ?? 0.0) * 100);
                        $basePct = (int) round(($probability->baseRate ?? 0.0) * 100);
                        $modifiers = is_array($probability->modifiers) ? $probability->modifiers : [];
                    @endphp
                    <div
                        class="rounded-r12 border border-border-soft bg-slate px-4 py-3"
                        data-testid="analytics-probability"
                    >
                        <div class="flex items-center justify-between gap-3">
                            <div class="flex items-center gap-2">
                                <span class="text-nano uppercase text-text-dim tracking-widest">
                                    Model probability
                                </span>
                                <x-mono-number size="md" color="text">{{ $pct }}%</x-mono-number>
                            </div>
                            @if (count($modifiers) > 0)
                                <button
                                    type="button"
                                    @click="showBreakdown = !showBreakdown"
                                    :aria-expanded="showBreakdown ? 'true' : 'false'"
                                    aria-controls="analytics-probability-breakdown"
                                    class="font-mono text-mono-xs uppercase tracking-widest
                                        text-text-mid hover:text-text transition-colors"
                                >
                                    <span x-show="!showBreakdown">Breakdown &darr;</span>
                                    <span x-show="showBreakdown" style="display:none">Hide &uarr;</span>
                                </button>
                            @endif
                        </div>

                        <div class="mt-1 text-nano uppercase text-text-dim tracking-widest">
                            Base <span class="font-mono text-text-mid">{{ $basePct }}%</span>
                            &middot; {{ count($modifiers) }} {{ count($modifiers) === 1 ? 'modifier' : 'modifiers' }}
                        </div>

                        @if (count($modifiers) > 0)
                            <div
                                id="analytics-probability-breakdown"
                                x-show="showBreakdown"
                                x-transition.opacity.duration.150ms
                                style="display: none"
                                class="mt-3 pt-3 border-t border-border-soft/60 space-y-1.5"
                            >
                                @foreach ($modifiers as $mod)
                                    @php
                                        $delta = (float) ($mod['delta'] ?? 0.0);
                                        $sign = $delta > 0 ? '+' : '';
                                        $deltaPct = $sign . number_format($delta * 100, 1) . '%';
                                        $tone = $delta > 0
                                            ? 'text-green'
                                            : ($delta < 0 ? 'text-red' : 'text-text-mid');
                                    @endphp
                                    <div class="flex items-baseline justify-between gap-3">
                                        <span class="text-[12px] text-text-mid leading-tight">
                                            {{ $mod['label'] ?? '—' }}
                                        </span>
                                        <span class="font-mono text-mono-xs {{ $tone }} tracking-normal">
                                            {{ $deltaPct }}
                                        </span>
                                    </div>
                                    @if (! empty($mod['rationale']))
                                        <div class="text-nano text-text-dim leading-tight -mt-1">
                                            {{ $mod['rationale'] }}
                                        </div>
                                    @endif
                                @endforeach

                                @if ($probability->breakdown !== '')
                                    <div class="pt-2 mt-2 border-t border-border-soft/40 font-mono text-mono-xs text-text-dim tracking-normal leading-snug">
                                        {{ $probability->breakdown }}
                                    </div>
                                @endif
                            </div>
                        @endif
                    </div>
                @endif

                {{-- Matchup card (sport-dispatched) --------------------- --}}
                @if ($hasMatchup)
                    <div
                        class="rounded-r12 border border-border-soft bg-slate px-4 py-3"
                        data-testid="analytics-matchup"
                        wire:key="analytics-matchup-{{ $sportValue }}"
                    >
                        <x-dynamic-component
                            :component="$matchupComponent"
                            :context="$matchupCtx"
                        />
                    </div>
                @endif

                {{-- Historical baseline strip -------------------------- --}}
                @if ($hasBase)
                    <div
                        class="rounded-r12 border border-border-soft bg-slate px-4 py-3"
                        data-testid="analytics-baseline"
                    >
                        <x-historical-baseline :result="$baseline" />
                    </div>
                @endif
            </div>
        @endif

        {{-- 2c. Betslip screenshot auto-fill (vision OCR via Claude) ---
             Drop-zone + inline status chip. Fail-soft: a parse error, a
             missing API key, or a low-confidence read never blocks manual
             entry — the chip just colors amber and nudges verification. --}}
        <div
            x-data="{
                dragging: false,
                onDrop(event) {
                    event.preventDefault();
                    this.dragging = false;
                    const files = event.dataTransfer?.files;
                    if (files && files.length > 0) {
                        $refs.betslipFile.files = files;
                        $refs.betslipFile.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                },
            }"
            wire:key="betslip-drop-zone"
        >
            <x-eyebrow class="mb-2.5">Betslip auto-fill</x-eyebrow>

            <label
                for="betslip-image"
                @dragover.prevent="dragging = true"
                @dragleave.prevent="dragging = false"
                @drop="onDrop($event)"
                :class="dragging ? 'border-green bg-green/[0.06]' : 'border-border-soft bg-slate'"
                class="relative flex items-center justify-between gap-3 px-4 py-3
                    rounded-r10 border-2 border-dashed cursor-pointer
                    transition-colors duration-150"
            >
                <div class="flex items-center gap-3 min-w-0">
                    <span
                        aria-hidden="true"
                        class="flex-none w-8 h-8 rounded-r8 bg-slate border border-border-soft
                            flex items-center justify-center text-text-mid"
                    >
                        <svg width="16" height="16" viewBox="0 0 16 16" fill="none" aria-hidden="true">
                            <path d="M8 10V2M8 2L5 5M8 2l3 3" stroke="currentColor" stroke-width="1.5"
                                stroke-linecap="round" stroke-linejoin="round"/>
                            <path d="M2 10v2.5A1.5 1.5 0 0 0 3.5 14h9a1.5 1.5 0 0 0 1.5-1.5V10"
                                stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                        </svg>
                    </span>
                    <div class="min-w-0">
                        <div class="text-[13px] font-medium text-text leading-tight">
                            Drop a betslip screenshot to auto-fill
                        </div>
                        <div class="text-nano uppercase tracking-widest text-text-dim mt-0.5">
                            FanDuel · DraftKings · BetMGM · Caesars
                        </div>
                    </div>
                </div>

                <span
                    wire:loading
                    wire:target="betslipImage,updatedBetslipImage"
                    class="flex-none font-mono text-mono-xs uppercase tracking-widest text-green"
                >
                    Reading the slip...
                </span>

                <input
                    id="betslip-image"
                    x-ref="betslipFile"
                    type="file"
                    accept="image/png,image/jpeg,image/jpg,image/webp"
                    wire:model="betslipImage"
                    class="absolute inset-0 w-full h-full opacity-0 cursor-pointer"
                    aria-label="Upload a betslip screenshot"
                />
            </label>

            @error('betslipImage')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror

            {{-- Status chip — only shown after an attempt. Amber tint for
                 low-confidence reads so the user re-checks the fields. --}}
            @if ($this->betslipStatus !== null)
                @php
                    $isLow = ($this->betslipConfidence ?? 'low') === 'low';
                @endphp
                <div
                    role="status"
                    wire:key="betslip-status-{{ md5((string) $this->betslipStatus) }}"
                    class="mt-2 flex items-center justify-between gap-2 px-3 py-2 rounded-r10 border
                        @if($isLow) border-amber/60 bg-amber/[0.08] text-amber
                        @else border-green/60 bg-green/[0.08] text-green
                        @endif"
                >
                    <div class="flex items-center gap-2 min-w-0">
                        <span aria-hidden="true" class="flex-none text-[11px] font-bold">
                            @if($isLow) ! @else &check; @endif
                        </span>
                        <span class="text-[12px] leading-tight truncate">
                            {{ $this->betslipStatus }}@if($isLow) · verify before saving@endif
                        </span>
                    </div>
                    <button
                        type="button"
                        wire:click="dismissBetslipStatus"
                        class="flex-none text-current/70 hover:text-current text-base leading-none"
                        aria-label="Dismiss"
                    >&times;</button>
                </div>
            @endif
        </div>

        {{-- 3. Player name (with Alpine client-side autocomplete) ------ --}}
        <div
            x-data="playerAutocomplete()"
            x-init="init()"
            x-effect="onSportChange($wire.sport)"
        >
            <x-eyebrow class="mb-2.5">Player</x-eyebrow>
            <div class="relative">
                <svg
                    class="absolute left-4 top-1/2 -translate-y-1/2 pointer-events-none z-10"
                    width="16" height="16" viewBox="0 0 16 16" fill="none"
                    aria-hidden="true"
                >
                    <circle cx="7" cy="7" r="5" stroke="#4D5568" stroke-width="1.5"/>
                    <path d="M11 11l3 3" stroke="#4D5568" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
                <input
                    type="text"
                    x-model="query"
                    @input.debounce.100ms="filter()"
                    @focus="showList = true; filter()"
                    @blur="closeSoon()"
                    @keydown.arrow-down.prevent="highlight = Math.min(highlight + 1, matches.length - 1)"
                    @keydown.arrow-up.prevent="highlight = Math.max(highlight - 1, 0)"
                    @keydown.enter.prevent="matches[highlight] ? select(matches[highlight]) : $wire.set('player_name', query)"
                    @keydown.escape="showList = false"
                    autocomplete="off"
                    maxlength="120"
                    placeholder="Search player…"
                    aria-label="Player name"
                    aria-autocomplete="list"
                    class="w-full pl-11 pr-24 py-4 bg-slate border border-border-soft rounded-r12
                        text-[17px] font-medium text-text placeholder:text-text-dim
                        outline-none focus:border-green/60 transition-colors"
                >
                @if ($meta !== '')
                    <div class="absolute right-3.5 top-1/2 -translate-y-1/2 pointer-events-none">
                        <x-mono-number size="xs" color="text-dim">{{ $meta }}</x-mono-number>
                    </div>
                @endif

                {{-- Autocomplete dropdown --}}
                <div
                    x-show="showList && matches.length > 0"
                    x-transition.opacity.duration.100ms
                    @click.outside="showList = false"
                    class="absolute left-0 right-0 top-full mt-1 z-30
                        bg-slate-mid border border-border-soft rounded-r12
                        overflow-hidden shadow-cta"
                    style="display: none"
                >
                    <ul role="listbox">
                        <template x-for="(p, i) in matches" :key="p.name">
                            <li
                                @mousedown.prevent="select(p)"
                                @mouseenter="highlight = i"
                                role="option"
                                :aria-selected="highlight === i"
                                class="px-4 py-3 flex items-center justify-between gap-3 cursor-pointer
                                    transition-colors"
                                :class="highlight === i ? 'bg-slate-edge' : ''"
                            >
                                <span class="text-[14px] font-medium text-text" x-text="p.name"></span>
                                <span
                                    class="font-mono text-mono-xs text-text-dim tracking-[0.06em]"
                                    x-text="p.team + ' · ' + p.pos"
                                ></span>
                            </li>
                        </template>
                    </ul>
                    <div class="px-4 py-2 border-t border-border text-mono-nano font-mono text-text-dim tracking-[0.06em] uppercase">
                        <span x-text="matches.length"></span> matches
                        <template x-if="all.length > matches.length">
                            <span> · showing top 8</span>
                        </template>
                    </div>
                </div>

                {{-- "No match" hint --}}
                <div
                    x-show="showList && query.length >= 2 && matches.length === 0 && !loading"
                    x-transition.opacity.duration.100ms
                    class="absolute left-0 right-0 top-full mt-1 z-30
                        bg-slate-mid border border-border-soft rounded-r12
                        px-4 py-3 text-body text-text-mid"
                    style="display: none"
                >
                    No match — will file "<span class="text-text" x-text="query"></span>" as typed.
                </div>
            </div>

            <div class="mt-2 grid grid-cols-[1fr_1fr] gap-2">
                <input
                    type="text"
                    wire:model.blur="team"
                    maxlength="8"
                    placeholder="Team (HOU)"
                    aria-label="Team"
                    class="w-full px-3 py-2 bg-slate border border-border rounded-r10
                        font-mono text-mono-sm uppercase tracking-[0.06em] text-text-mid
                        placeholder:text-text-dim outline-none focus:border-green/40 transition-colors"
                >
                <input
                    type="text"
                    wire:model.blur="position"
                    maxlength="6"
                    placeholder="{{ $sportValue === 'MLB' ? 'Pos (DH)' : ($sportValue === 'NBA' ? 'Pos (SG)' : 'Pos (WR)') }}"
                    aria-label="Position"
                    class="w-full px-3 py-2 bg-slate border border-border rounded-r10
                        font-mono text-mono-sm uppercase tracking-[0.06em] text-text-mid
                        placeholder:text-text-dim outline-none focus:border-green/40 transition-colors"
                >
            </div>

            @error('player_name')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
            @error('team')
                <p class="mt-1 text-meta text-red">{{ $message }}</p>
            @enderror
            @error('position')
                <p class="mt-1 text-meta text-red">{{ $message }}</p>
            @enderror
        </div>

        {{-- 3b. Player stats card (MLB, best-effort) ----------------
            Compact scouting block that hydrates as soon as the Alpine
            autocomplete picks a player (or a pasted name resolves
            against the roster). Empty strings on individual lines just
            hide that row so partial data still renders cleanly.
        --}}
        @if ($this->playerStats !== null)
            @php
                $ps = $this->playerStats;
                $showAny = $ps->season_line !== ''
                    || $ps->last_15     !== ''
                    || $ps->vs_lhp      !== ''
                    || $ps->vs_rhp      !== '';
            @endphp
            @if ($showAny)
                <div
                    role="region"
                    aria-label="Player stats"
                    class="rounded-r12 border border-border-soft bg-slate px-4 py-3 space-y-2"
                    wire:key="player-stats-{{ $this->mlbId }}"
                >
                    @if ($ps->season_line !== '')
                        <div class="flex items-center justify-between gap-3">
                            <x-mono-number size="sm" color="text">
                                {{ $ps->season_line }}
                            </x-mono-number>
                            <span class="text-nano uppercase text-text-dim tracking-widest">
                                Season
                            </span>
                        </div>
                    @endif

                    @if ($ps->last_15 !== '')
                        <div class="flex items-center justify-between gap-3">
                            <x-mono-number size="sm" color="text-mid">
                                {{ $ps->last_15 }}
                            </x-mono-number>
                            @if ($ps->hot_streak)
                                <span
                                    class="text-mono-xs font-mono text-amber tracking-widest"
                                    aria-label="Hot streak — last 15 slugging above season baseline"
                                    title="Hot streak"
                                >
                                    &#x1F525; HOT
                                </span>
                            @endif
                        </div>
                    @endif

                    @if ($ps->vs_lhp !== '' || $ps->vs_rhp !== '')
                        <div class="grid grid-cols-2 gap-3 pt-1 border-t border-border-soft/50">
                            <div>
                                <div class="text-nano uppercase text-text-dim tracking-widest">
                                    vs LHP
                                </div>
                                <x-mono-number size="sm" color="text">
                                    {{ $ps->vs_lhp !== '' ? $ps->vs_lhp : '—' }}
                                </x-mono-number>
                            </div>
                            <div>
                                <div class="text-nano uppercase text-text-dim tracking-widest">
                                    vs RHP
                                </div>
                                <x-mono-number size="sm" color="text">
                                    {{ $ps->vs_rhp !== '' ? $ps->vs_rhp : '—' }}
                                </x-mono-number>
                            </div>
                        </div>
                    @endif
                </div>
            @endif
        @endif

        {{-- 4. Odds row ------------------------------------------- --}}
        <div>
            <x-eyebrow class="mb-2.5">Odds</x-eyebrow>
            <div class="grid grid-cols-2 gap-2">
                <div>
                    <input
                        type="text"
                        wire:model.blur="odds_at_flag"
                        inputmode="numeric"
                        placeholder="-110"
                        aria-label="Odds at flag"
                        required
                        class="w-full px-3 py-3 bg-slate border border-border-soft rounded-r10
                            font-mono text-mono-md text-text placeholder:text-text-dim
                            outline-none focus:border-green/60 transition-colors"
                    >
                    <p class="mt-1 text-nano uppercase text-text-dim tracking-widest">
                        Odds at flag · required
                    </p>
                </div>
                <div>
                    <input
                        type="text"
                        wire:model.blur="odds_at_close"
                        inputmode="numeric"
                        placeholder="+250"
                        aria-label="Odds at close"
                        class="w-full px-3 py-3 bg-slate border border-border-soft rounded-r10
                            font-mono text-mono-md text-text placeholder:text-text-dim
                            outline-none focus:border-green/60 transition-colors"
                    >
                    <p class="mt-1 text-nano uppercase text-text-dim tracking-widest">
                        Odds at close · add later
                    </p>
                </div>
            </div>
            @error('odds_at_flag')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
            @error('odds_at_close')
                <p class="mt-1 text-meta text-red">{{ $message }}</p>
            @enderror

            {{-- Bankroll — units staked on this flag. Defaults to 1u so the
                 "just log it" flow works with zero extra typing. Blank means
                 no bankroll tracking for this flag (it still counts toward
                 hit rate). --}}
            <div class="mt-4">
                <label for="units_staked_input"
                       class="block text-nano uppercase text-text-dim tracking-widest mb-2">
                    Units staked
                </label>
                <input
                    id="units_staked_input"
                    type="number"
                    step="0.25"
                    min="0"
                    max="100"
                    wire:model.blur="units_staked"
                    placeholder="1.0"
                    inputmode="decimal"
                    class="w-full max-w-[8rem] rounded-r10 border border-border-soft bg-slate-mid/40 px-3 py-2 font-mono text-mono-md text-text focus:outline-none focus:border-green"
                >
                <p class="mt-1 text-nano uppercase text-text-dim tracking-widest">
                    Default 1.0 · blank = untracked
                </p>
                @error('units_staked')
                    <p class="mt-1 text-meta text-red">{{ $message }}</p>
                @enderror
            </div>

            {{-- Line-shopping quick links.  Only appears when we have both a
                 sport (always true — enum default MLB) AND a player name.
                 Opens each book in a new tab so the user never loses the
                 half-filled form. --}}
            @if (trim($this->player_name) !== '')
                @php
                    $lineShopLinks = app(\App\Services\LineShoppingService::class)
                        ->linksFor($sportValue, $this->player_name, $this->team);
                @endphp
                <div class="mt-3" data-testid="line-shop-row">
                    <p class="text-nano uppercase text-text-dim tracking-widest mb-2">
                        Compare odds elsewhere &rarr;
                    </p>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($lineShopLinks as $link)
                            <a
                                href="{{ $link['url'] }}"
                                target="_blank"
                                rel="noopener noreferrer"
                                title="{{ $link['book'] }}"
                                aria-label="Open {{ $link['book'] }} in new tab"
                                class="inline-flex items-center px-2.5 py-1 rounded-r8
                                    bg-slate border border-border-soft
                                    font-mono text-mono-xs uppercase tracking-[0.06em] text-text-mid
                                    hover:text-text hover:border-green/40 transition-colors"
                            >
                                {{ $link['label'] }}
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        {{-- 5. Observation textarea ------------------------------ --}}
        <div>
            <div class="flex justify-between items-center mb-2.5">
                <x-eyebrow>What you saw · required</x-eyebrow>
                <span class="font-mono text-mono-xs {{ $counterColor }} tracking-normal">
                    {{ $count }} / 200
                </span>
            </div>
            <textarea
                wire:model.live.debounce.150ms="observation_note"
                maxlength="200"
                rows="4"
                required
                placeholder="{{ $sportValue === 'MLB' ? 'What did you see? Bat speed, timing, matchup, weather…' : ($sportValue === 'NBA' ? 'What did you see? Shot form, spacing, matchup, minutes…' : 'What did you see? Route, snaps, matchup, script…') }}"
                aria-label="Observation"
                class="w-full px-4 py-4 bg-slate border border-border-soft rounded-r12
                    text-[15px] leading-[1.5] text-text placeholder:text-text-dim
                    outline-none resize-none h-24 focus:border-green/60 transition-colors"
            ></textarea>
            @error('observation_note')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
        </div>

        {{-- 6. Confidence tier (auto, read-only) ----------------- --}}
        <div>
            <div class="flex justify-between items-baseline mb-2.5">
                <x-eyebrow>Confidence</x-eyebrow>
                <span class="text-nano uppercase text-text-dim tracking-widest">
                    Auto · from factors
                </span>
            </div>
            <div class="grid grid-cols-3 gap-2" role="group" aria-label="Confidence (derived)">
                @foreach (['watch', 'medium', 'high'] as $tv)
                    @php $active = $tierValue === $tv; @endphp
                    <div
                        aria-current="{{ $active ? 'true' : 'false' }}"
                        class="py-3.5 px-2 rounded-r12 text-left border transition-all duration-150 cursor-default
                            @if($active) bg-green/10 border-green
                            @else bg-slate border-border-soft opacity-60
                            @endif"
                    >
                        <x-tier-dot
                            :tier="$tv"
                            :glow="$active && $tv === 'high'"
                            :srLabel="false"
                            class="mb-2"
                        />
                        <div class="text-[13px] font-semibold tracking-[0.02em]
                            @if($active) text-text @else text-text-mid @endif">
                            {{ $tierMeta[$tv]['label'] }}
                        </div>
                        <div class="font-mono text-mono-nano mt-0.5
                            @if($active && $tv === 'high') text-green
                            @elseif($active) text-text-mid
                            @else text-text-dim @endif">
                            {{ $tierMeta[$tv]['sub'] }}
                        </div>
                    </div>
                @endforeach
            </div>
            <p class="mt-2 text-nano uppercase text-text-dim tracking-widest">
                Tier is set automatically by factor count.
            </p>
            @error('confidence_tier')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
        </div>

        {{-- 7. Conversion window (1 / 2 only) -------------------- --}}
        <div>
            <x-eyebrow class="mb-2.5">Conversion window</x-eyebrow>
            <div class="grid grid-cols-2 gap-2" role="radiogroup" aria-label="Conversion window">
                @foreach ([1, 2] as $days)
                    @php $active = $window === $days; @endphp
                    <button
                        type="button"
                        wire:click="$set('conversion_window_days', {{ $days }})"
                        role="radio"
                        aria-checked="{{ $active ? 'true' : 'false' }}"
                        class="py-3.5 rounded-r12 text-center border transition-all duration-150
                            @if($active) bg-green/[0.08] border-green
                            @else bg-slate border-border-soft
                            @endif"
                    >
                        <div class="text-[22px] font-semibold leading-none
                            @if($active) text-green @else text-text-mid @endif">
                            {{ $days }}
                        </div>
                        <div class="font-mono text-mono-nano mt-1 tracking-[0.08em]
                            @if($active) text-green @else text-text-dim @endif">
                            {{ $days === 1 ? 'DAY' : 'DAYS' }}
                        </div>
                    </button>
                @endforeach
            </div>
            @error('conversion_window_days')
                <p class="mt-2 text-meta text-red">{{ $message }}</p>
            @enderror
        </div>

        {{-- Non-visible submit — Return-key form submit. --}}
        <button type="submit" class="sr-only" tabindex="-1">Submit</button>
    </form>

    {{-- Alpine player-autocomplete component (unchanged). --}}
    <script>
        function playerAutocomplete() {
            return {
                query:      @js($this->player_name ?? ''),
                all:        [],
                matches:    [],
                showList:   false,
                highlight:  0,
                loading:    false,
                loadedSport: null,
                closeTimer: null,

                init() {
                    this.load(this.$wire.get('sport'));
                },

                onSportChange(sport) {
                    if (sport !== this.loadedSport) {
                        this.load(sport);
                    }
                },

                async load(sport) {
                    if (!sport) return;
                    this.loading = true;
                    this.loadedSport = sport;
                    try {
                        const res = await fetch(`/players/${sport.toLowerCase()}.json`, {cache: 'default'});
                        if (!res.ok) throw new Error('roster load ' + res.status);
                        const j = await res.json();
                        this.all = j.players || [];
                    } catch (e) {
                        console.warn('Player roster load failed:', e);
                        this.all = [];
                    }
                    this.loading = false;
                    this.filter();
                },

                filter() {
                    const q = (this.query || '').trim().toLowerCase();
                    if (q.length < 2) { this.matches = []; return; }
                    this.matches = this.all
                        .filter(p => p.name.toLowerCase().includes(q))
                        .slice(0, 8);
                    this.highlight = 0;
                },

                select(p) {
                    this.query = p.name;
                    this.matches = [];
                    this.showList = false;
                    this.$wire.set('player_name', p.name);
                    this.$wire.set('team', p.team);
                    this.$wire.set('position', p.pos);
                    // mlb_id may be null for non-MLB rosters or older
                    // sync outputs; the Livewire hook clears the stats
                    // card when it receives null / 0.
                    this.$wire.set('mlbId', p.mlb_id ?? null);
                },

                closeSoon() {
                    clearTimeout(this.closeTimer);
                    this.closeTimer = setTimeout(() => {
                        this.showList = false;
                        if (this.query) this.$wire.set('player_name', this.query);
                    }, 180);
                },
            };
        }
    </script>

    {{-- Sticky File Flag / Save Changes CTA -------------------------- --}}
    <div class="fixed bottom-0 left-0 right-0 z-50 px-6 pt-5 pb-8 pointer-events-none"
         style="background: linear-gradient(to top, #0A0E1A 60%, rgba(10,14,26,0) 100%);">
        <div class="max-w-2xl mx-auto pointer-events-auto">
            <button
                type="button"
                wire:click="save"
                wire:loading.attr="disabled"
                wire:loading.class="opacity-70"
                @disabled(! $this->canSubmit)
                class="w-full py-4 rounded-r14 bg-green text-canvas
                    text-[15px] font-bold tracking-[0.06em] uppercase
                    flex items-center justify-center gap-2.5 shadow-cta
                    transition-opacity
                    disabled:opacity-40 disabled:cursor-not-allowed
                    disabled:shadow-none"
            >
                <span wire:loading.remove wire:target="save">
                    {{ $isEdit ? 'Save Changes' : 'File Flag' }}
                </span>
                <span wire:loading wire:target="save">
                    {{ $isEdit ? 'Saving…' : 'Filing…' }}
                </span>
                <span class="font-mono text-[11px] opacity-60 tracking-[0.1em] text-canvas"
                      wire:loading.remove wire:target="save"
                      aria-hidden="true">&#x21B5;</span>
            </button>
        </div>
    </div>
</div>
