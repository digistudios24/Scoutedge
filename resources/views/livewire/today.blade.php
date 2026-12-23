@push('styles')
<style>
    /* ===== /today micro-animations, CSS only, no JS ===== */

    /* Card entry: soft rise + fade. Stagger applied via inline delay per row. */
    @keyframes today-card-in {
        from { opacity: 0; transform: translate3d(0, 8px, 0); }
        to   { opacity: 1; transform: translate3d(0, 0, 0); }
    }
    .today-fade-up {
        animation: today-card-in 420ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
    }

    /* Gold #1: diagonal shine sweep across the digit every 4 seconds. */
    @keyframes rank-shine {
        0%   { background-position: -100% 0; }
        45%  { background-position: 200% 0; }
        100% { background-position: 200% 0; }
    }
    .rank-shine-gold {
        background-image: linear-gradient(
            110deg,
            #FDE047 0%,
            #FACC15 30%,
            #FFF8CC 45%,
            #FACC15 60%,
            #F59E0B 100%
        );
        background-size: 200% 100%;
        background-clip: text;
        -webkit-background-clip: text;
        color: transparent;
        animation: rank-shine 4s ease-in-out infinite;
    }

    /* Elite score number: gentle heartbeat so top-tier plays feel alive. */
    @keyframes score-pulse {
        0%, 100% { opacity: 1; transform: scale(1); }
        50%      { opacity: 0.85; transform: scale(1.03); }
    }
    .score-elite-pulse {
        animation: score-pulse 2.2s ease-in-out infinite;
    }

    /* ATTACK pill: subtle breathing glow so the "hit this pitcher" tag pulls
       the eye without shouting. */
    @keyframes attack-breathe {
        0%, 100% { box-shadow: 0 0 0 0 rgba(0, 255, 135, 0.0); }
        50%      { box-shadow: 0 0 16px 0 rgba(0, 255, 135, 0.35); }
    }
    .attack-breathe {
        animation: attack-breathe 3s ease-in-out infinite;
    }

    /* ================================================================
       AMBIENT MOTION, Propalytics-style life inside the leaderboard.
       ================================================================ */

    /* The section that wraps the top-picks list becomes a positioned
       stage for the motes + orbs, both rendered behind the cards via
       z-index. */
    .top-picks-stage {
        position: relative;
        isolation: isolate; /* new stacking context so nothing bleeds */
    }
    .top-picks-stage > .top-picks-content {
        position: relative;
        z-index: 1;
    }

    /* Colored ambient orbs, 3 blurred blobs drift very slowly. */
    .orb-layer {
        position: absolute;
        inset: -80px 0;
        overflow: hidden;
        pointer-events: none;
        z-index: 0;
    }
    .orb {
        position: absolute;
        width: 320px;
        height: 320px;
        border-radius: 50%;
        filter: blur(80px);
        opacity: 0.35;
        will-change: transform;
    }
    .orb.a { background: rgba(0, 255, 135, 0.55); left:  -60px; top:   40px; animation: orb-drift-a 22s ease-in-out infinite alternate; }
    .orb.b { background: rgba(255, 181, 71, 0.45); right: -80px; top:  260px; animation: orb-drift-b 28s ease-in-out infinite alternate; }
    .orb.c { background: rgba(167, 139, 250, 0.40); left:   40%; bottom: 80px; animation: orb-drift-c 32s ease-in-out infinite alternate; }
    @keyframes orb-drift-a {
        0%   { transform: translate3d(0, 0, 0)      scale(1); }
        50%  { transform: translate3d(40px, 60px, 0) scale(1.1); }
        100% { transform: translate3d(-20px, 20px, 0) scale(0.95); }
    }
    @keyframes orb-drift-b {
        0%   { transform: translate3d(0, 0, 0)       scale(1); }
        50%  { transform: translate3d(-60px, 30px, 0) scale(1.15); }
        100% { transform: translate3d(30px, -40px, 0) scale(1); }
    }
    @keyframes orb-drift-c {
        0%   { transform: translate3d(0, 0, 0)       scale(1); }
        50%  { transform: translate3d(50px, -50px, 0) scale(0.9); }
        100% { transform: translate3d(-30px, 40px, 0) scale(1.05); }
    }

    /* Floating motes, small dust specks slowly rising through the stage.
       Positions + delays are staggered so no two motes clump. */
    .mote-field {
        position: absolute;
        inset: 0;
        overflow: hidden;
        pointer-events: none;
        z-index: 0;
    }
    .mote {
        position: absolute;
        width: 2px;
        height: 2px;
        background: rgba(255, 255, 255, 0.55);
        border-radius: 50%;
        bottom: -10px;
        animation: mote-drift 20s linear infinite;
    }
    @keyframes mote-drift {
        0%   { transform: translate3d(0, 0, 0);       opacity: 0; }
        10%  {                                        opacity: 0.7; }
        90%  {                                        opacity: 0.7; }
        100% { transform: translate3d(30px, -640px, 0); opacity: 0; }
    }

    /* Gold-tinted motes drift near the #1 pick for extra energy. */
    .mote.gold { background: rgba(250, 204, 21, 0.75); }

    /* ================================================================
       ROTATING CONIC BORDER, only the #1 gold pick gets it.
       The card sits inside a padded wrapper whose ::before draws a
       spinning conic gradient. mask/clip keeps it as an outline, not
       a full fill.
       ================================================================ */
    @keyframes ring-rotate {
        to { transform: rotate(360deg); }
    }
    .top-pick-ring {
        position: relative;
        border-radius: 16px;
        padding: 1.5px;
        overflow: hidden;
    }
    .top-pick-ring::before {
        content: "";
        position: absolute;
        inset: -60%;
        z-index: 0;
        background: conic-gradient(
            from 0deg,
            transparent 0deg,
            rgba(250, 204, 21, 0.9) 40deg,
            rgba(253, 224, 71, 1) 55deg,
            rgba(250, 204, 21, 0.9) 70deg,
            transparent 130deg,
            transparent 220deg,
            rgba(250, 204, 21, 0.7) 260deg,
            transparent 320deg
        );
        animation: ring-rotate 5s linear infinite;
    }
    .top-pick-ring > .top-pick-ring-inner {
        position: relative;
        z-index: 1;
        border-radius: 14.5px;
        background: rgb(10, 14, 26); /* --navy solid so the ring reads as a border */
        overflow: hidden;
    }

    /* Respect users who ask their OS to reduce motion. */
    @media (prefers-reduced-motion: reduce) {
        .today-fade-up,
        .rank-shine-gold,
        .score-elite-pulse,
        .attack-breathe,
        .orb,
        .mote,
        .top-pick-ring::before {
            animation: none !important;
        }
    }
</style>
@endpush

@php
    $slate     = $this->slate;
    $dateLabel = $this->dateLabel;
    $gameCount = count($slate);
    $sport     = strtoupper((string) $this->sport);
    $isNfl     = $sport === 'NFL';
    $isNhl     = $sport === 'NHL';
    $isNba     = $sport === 'NBA';
    $isMlb     = $sport === 'MLB';
    $dayTitle  = $this->slateDayTitle;

    $topPicksSubtitle = match ($sport) {
        'NFL'   => 'Most likely to score a TD',
        'NHL'   => 'Most likely to score a goal',
        'NBA'   => 'Most likely to score the first basket',
        default => 'Most likely to home run',
    };
    $topPicksRankedBy = match ($sport) {
        'NFL'   => 'Ranked by TD Score',
        'NHL'   => 'Ranked by Goal Score',
        'NBA'   => 'Ranked by NBA Score',
        default => 'Ranked by HR Score',
    };
    $emptyBodyLabel = match ($sport) {
        'NFL'   => 'No games on the NFL slate.',
        'NHL'   => 'No games on the NHL slate.',
        'NBA'   => 'No games on the NBA slate.',
        default => 'No games on the slate.',
    };
    $emptyHintLabel = $isMlb ? 'Check back tomorrow.' : 'Check back on game day.';

    // Flat index for the ANALYSIS drawer hook, a stable, session-scoped id
    // per pick (game × player position) that survives the sport toggle.
    $flatIndex = 0;

    // Set of sport|player_name keys currently on today's watchlist. Read
    // once per render; the pick-card uses it to decide the star glyph's
    // filled / outline state. Defensive array cast so a view rendered
    // outside Today (unlikely) still gets a safe default.
    $watchedKeys = is_array($this->watchedKeys ?? null) ? $this->watchedKeys : [];

    // -----------------------------------------------------------------
    // KPI-strip inputs, computed by walking the slate once so we don't
    // hit any service twice. All null-safe (empty slate → ", " tiles).
    // The 4th tile is sport-aware: MLB counts ATTACK pitchers, NFL
    // counts ATTACK defenses (both are the sport's own matchup-boost
    // tag). "Pitcher: ATTACK" never again shows up under an NFL slate.
    // -----------------------------------------------------------------
    $topScore          = null;
    $eliteCount        = 0;
    $mlbAttackCount    = 0;
    $nflAttackCount    = 0;
    $nhlAttackCount    = 0;
    foreach ($slate as $game) {
        $players = is_array($game['players'] ?? null) ? $game['players'] : [];
        foreach ($players as $p) {
            if (! is_array($p)) continue;
            // Score block = whichever one this pick carries.
            $sb = is_array($p['hrScore']   ?? null) ? $p['hrScore']
                : (is_array($p['tdScore']  ?? null) ? $p['tdScore']
                : (is_array($p['goalScore']?? null) ? $p['goalScore']
                : (is_array($p['nbaScore']?? null) ? $p['nbaScore']
                : [])));
            $s = $sb['score'] ?? null;
            if (is_numeric($s) && ($topScore === null || $s > $topScore)) { $topScore = (int) $s; }
            if (($sb['tier'] ?? null) === 'elite')         { $eliteCount++; }
            if (($sb['pitcherTag'] ?? null) === 'ATTACK')  { $mlbAttackCount++; }
            if (($sb['defenseTag'] ?? null) === 'ATTACK')  { $nflAttackCount++; }
            if (($sb['goalieTag']  ?? null) === 'ATTACK')  { $nhlAttackCount++; }
            // NBA has no "ATTACK matchup" surface in v1 (no opponent
            // DRtg integration), so this tile shows the starter count
            // instead, the equivalent "edge you'd fade the public on".
            if (($sb['startingLineup'] ?? null) === true)  { $nbaAttackCount = ($nbaAttackCount ?? 0) + 1; }
        }
    }
    $nbaAttackCount = $nbaAttackCount ?? 0;

    $matchupCount = match ($sport) {
        'NFL'   => $nflAttackCount,
        'NHL'   => $nhlAttackCount,
        'NBA'   => $nbaAttackCount,
        default => $mlbAttackCount,
    };
    $matchupSub = match ($sport) {
        'NFL'   => 'Defense: ATTACK',
        'NHL'   => 'Goalie: ATTACK',
        'NBA'   => 'Rotation: STARTER',
        default => 'Pitcher: ATTACK',
    };
    $slateLabel = match ($sport) {
        'NFL'   => 'NFL slate',
        'NHL'   => 'NHL slate',
        'NBA'   => 'NBA slate',
        default => 'MLB slate',
    };

    $kpiTiles = [
        ['label' => 'Games',           'value' => $gameCount > 0 ? str_pad((string) $gameCount, 2, '0', STR_PAD_LEFT) : '-', 'tone' => 'neutral', 'delta' => $slateLabel],
        ['label' => 'Top Pick Score',  'value' => $topScore,                    'tone' => 'green',   'delta' => $topScore !== null ? 'Highest on the board' : 'No picks scored yet'],
        ['label' => 'Elite Picks',     'value' => $eliteCount > 0 ? str_pad((string) $eliteCount, 2, '0', STR_PAD_LEFT) : '-', 'tone' => $eliteCount > 0 ? 'green' : 'neutral', 'delta' => 'Tier: elite'],
        ['label' => 'Attack Matchups', 'value' => $matchupCount > 0 ? str_pad((string) $matchupCount, 2, '0', STR_PAD_LEFT) : '-', 'tone' => $matchupCount > 0 ? 'amber' : 'neutral', 'delta' => $matchupSub],
    ];

    $mobileTitle = $gameCount === 0
        ? 'Slate empty'
        : $gameCount.' '.\Illuminate\Support\Str::plural('game', $gameCount).' · '.$dateLabel;
    $desktopSub  = strtoupper($dateLabel).' · '.$gameCount.' '.\Illuminate\Support\Str::plural('game', $gameCount);

    // Append a slate-freshness marker when the sibling cache stamp
    // exists. Hidden on first-load (empty slate) and on cache drivers
    // where the stamp didn't survive — the chip just doesn't render.
    $freshness = $this->slateFreshness;
    if ($freshness !== null && $gameCount > 0) {
        $desktopSub .= ' · UPDATED '.strtoupper($freshness);
    }
@endphp

<div>
<x-desktop-header
    :eyebrow="$slateLabel"
    :title="$mobileTitle"
    :desktop-title="$dayTitle"
    accent="slate."
    :sub="$desktopSub"
>
    <x-slot:mobile-meta>
        <div class="text-right shrink-0">
            <x-mono-number size="xl" color="text" class="leading-none">
                {{ str_pad((string) $gameCount, 2, '0', STR_PAD_LEFT) }}
            </x-mono-number>
            <div class="text-nano uppercase text-text-dim mt-1 tracking-widest">Games</div>
        </div>
    </x-slot:mobile-meta>
</x-desktop-header>

<x-kpi-strip :tiles="$kpiTiles" />

<div class="pt-4 pb-6 space-y-5">

    {{-- =====================================================================
         Loading spinner, only shown for genuinely slow loads (>=750ms) via
         wire:loading.delay.long so cache-hit renders never flash it.
         ===================================================================== --}}
    <div wire:loading.delay.long class="text-center py-16">
        <div class="inline-flex flex-col items-center gap-3 text-text-mid px-6 max-w-lg mx-auto">
            <div class="flex items-center gap-3">
                <div class="w-4 h-4 border-2 border-green border-t-transparent rounded-full animate-spin" aria-hidden="true"></div>
                <span class="text-meta uppercase tracking-widest">
                    @if($isNfl)
                        Loading NFL slate…
                    @else
                        Loading tonight's slate…
                    @endif
                </span>
            </div>
            @if($isNfl)
                <p class="text-meta text-text-dim leading-snug">
                    First NFL load of the day can take up to a minute, we're pulling every team roster + recent-form + defense stats from ESPN. Won't take this long next time.
                </p>
            @endif
        </div>
    </div>

    <div wire:loading.delay.long.remove
         x-data="{
             q: '',
             matchCount: 0,
             applyFilter() {
                 const needle = this.q.toLowerCase().trim();
                 const searchActive = needle.length > 0;

                 // Hide the Top Picks podium entirely when the user is
                 // searching, it's a curated ranking that only makes sense
                 // for the full slate. Restore it when the query clears.
                 const topPicks = document.querySelector('[data-search-section=\'top-picks\']');
                 if (topPicks) topPicks.style.display = searchActive ? 'none' : '';

                 // For each game section: show pick cards whose aria-label
                 // matches, hide the rest. Then if a section ends up with
                 // zero matching picks visible, hide the WHOLE section (its
                 // header, scorelines, everything) so the UI stays clean,
                 // no empty game cards hanging around.
                 let totalVisible = 0;
                 document.querySelectorAll('[data-search-section=\'game\']').forEach(section => {
                     const picks = section.querySelectorAll('article[aria-label*=\' pick\']');
                     let sectionVisible = 0;
                     picks.forEach(el => {
                         const label = (el.getAttribute('aria-label') || '').toLowerCase();
                         const match = !searchActive || label.includes(needle);
                         el.style.display = match ? '' : 'none';
                         if (match) sectionVisible++;
                     });
                     // Hide the whole game section when searching + no matches
                     section.style.display = (searchActive && sectionVisible === 0) ? 'none' : '';
                     totalVisible += sectionVisible;
                 });

                 this.matchCount = searchActive ? totalVisible : -1;
             }
         }"
         x-init="$watch('q', () => applyFilter())"
         class="space-y-5">

        {{-- Sticky filter bar (sport tabs + min-score slider + sort). --}}
        <div class="px-6">
            <x-slate-filter-bar
                :sport="$sport"
                :game-count="$gameCount"
                :min-score="$minScore"
                :sort-by="$sortBy"
            />
        </div>

        {{-- Player search, pure Alpine client-side filter. No Livewire
             round-trip means no 405 risk even if Livewire JS is slow to boot.
             Matches against each pick card article's aria-label which always
             contains the player name (e.g. "Nathan MacKinnon anytime goal
             pick"). Hides non-matching cards via inline style. --}}
        <div class="px-6">
            <label class="sr-only" for="today-player-search">Search player</label>
            <div class="flex items-center gap-2 w-full rounded-r10 border border-border-soft
                        bg-slate/50 pl-3 pr-2 py-2
                        focus-within:border-green/50 focus-within:bg-slate/70
                        transition-colors">
                <svg class="w-4 h-4 text-text-dim shrink-0" viewBox="0 0 24 24" fill="none" aria-hidden="true">
                    <circle cx="11" cy="11" r="7" stroke="currentColor" stroke-width="1.5"/>
                    <path d="M20 20l-3-3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round"/>
                </svg>
                <input
                    id="today-player-search"
                    type="search"
                    x-model.debounce.100ms="q"
                    placeholder="Search player, McDavid, Judge, Mahomes…"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    class="flex-1 min-w-0 bg-transparent border-0 outline-none
                           text-[16px] md:text-meta text-text placeholder:text-text-dim py-0.5"
                >
                <button
                    type="button"
                    x-show="q.length > 0"
                    style="display: none;"
                    @click="q = ''"
                    class="shrink-0 w-6 h-6 grid place-items-center rounded-full
                           text-text-dim hover:text-text hover:bg-slate-mid/60
                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
                    aria-label="Clear search">
                    <span aria-hidden="true" class="text-lg leading-none">&times;</span>
                </button>
            </div>

            {{-- Search result count / no-matches state --}}
            <div x-show="matchCount >= 0 && q.length > 0"
                 style="display: none;"
                 class="mt-2 text-nano uppercase tracking-widest text-text-dim px-1 flex items-center gap-1.5">
                <template x-if="matchCount > 0">
                    <span>
                        <span class="text-text font-mono" x-text="matchCount"></span>
                        <span x-text="matchCount === 1 ? 'pick matches' : 'picks match'"></span>
                        <span>"</span><span x-text="q"></span><span>"</span>
                    </span>
                </template>
                <template x-if="matchCount === 0">
                    <span class="text-amber">
                        No player matching "<span x-text="q"></span>" on today's slate.
                        Try switching sports or clearing the search.
                    </span>
                </template>
            </div>
        </div>

        {{-- NFL prop-market tabs, ANY TD is the default surface; RUSH YDS
             and REC YDS filter the slate to volume-driven positions for
             those markets. Hidden on MLB (single-market: HR). --}}
        @if ($sport === 'NFL' && $gameCount > 0)
            <div class="px-6">
                <div class="overflow-x-auto -mx-6 px-6">
                    <div role="tablist" aria-label="NFL prop market"
                         class="flex items-center gap-1 min-w-max">
                        @php
                            $markets = [
                                'ANY_TD'   => 'Any TD',
                                'RUSH_YDS' => 'Rush Yds',
                                'REC_YDS'  => 'Receptions',
                            ];
                        @endphp
                        @foreach($markets as $key => $label)
                            @php $active = $nflMarket === $key; @endphp
                            <button
                                type="button"
                                role="tab"
                                aria-selected="{{ $active ? 'true' : 'false' }}"
                                wire:click="setNflMarket('{{ $key }}')"
                                @class([
                                    'px-3 py-1.5 text-micro uppercase tracking-widest font-semibold transition-colors relative',
                                    'text-green' => $active,
                                    'text-text-dim hover:text-text' => ! $active,
                                ])
                            >
                                {{ $label }}
                                @if($active)
                                    <span class="absolute left-3 right-3 -bottom-px h-0.5 bg-green rounded-full"></span>
                                @endif
                            </button>
                        @endforeach
                    </div>
                </div>
                <p class="mt-2 text-nano uppercase tracking-widest text-text-dim">
                    @switch($nflMarket)
                        @case('RUSH_YDS') Rushers ranked by TD score, usage-heavy backs surface first. @break
                        @case('REC_YDS')  Pass-catchers ranked by TD score, target volume wins the tab. @break
                        @default          Any position, any scoring play cashes.
                    @endswitch
                </p>
            </div>
        @endif

        {{-- =================================================================
             Empty state, no games at all (schedule empty or all-cut).
             ================================================================= --}}
        @if ($gameCount === 0)
            <div class="px-6">
                <div class="rounded-r14 border border-border-soft bg-slate/40 px-5 py-8 text-center">
                    <div class="text-eyebrow uppercase text-text-dim mb-2 tracking-widest">No games</div>
                    <div class="text-card text-text">{{ $emptyBodyLabel }}</div>
                    <div class="text-meta text-text-mid mt-1">{{ $emptyHintLabel }}</div>
                </div>
            </div>
        @else

        {{-- Correlated stacks, sport-aware. NFL: QB + top WR/TE on the
             same team. MLB: top two HR hitters on the same team in a
             high-implied game. Books price prop legs independently;
             these pairs correlate for real EV. --}}
        @php $stacks = $this->correlatedStacks; @endphp
        @if (! empty($stacks))
            @php $copy = $this->stacksCopy; @endphp
            <section class="px-6">
                <div class="mb-3">
                    <x-eyebrow color="green">{{ $copy['title'] }}</x-eyebrow>
                    <div class="text-card text-text mt-1">{{ $copy['subtitle'] }}</div>
                    <p class="mt-1 text-meta text-text-mid max-w-md">{{ $copy['body'] }}</p>
                </div>
                <div class="grid md:grid-cols-2 lg:grid-cols-3 gap-3">
                    @foreach ($stacks as $stack)
                        @php
                            // Dual-shape stack: NFL has qb/target, MLB has leg_a/leg_b.
                            $legA = $stack['qb']    ?? $stack['leg_a']    ?? null;
                            $legB = $stack['target']?? $stack['leg_b']    ?? null;
                            if ($legA === null || $legB === null) continue;

                            // Score block depends on sport (tdScore vs hrScore).
                            $aScore = (int) (($legA['tdScore']['score'] ?? $legA['hrScore']['score']) ?? 0);
                            $bScore = (int) (($legB['tdScore']['score'] ?? $legB['hrScore']['score']) ?? 0);
                            $combined = (int) ($stack['combined'] ?? 0);
                            $comboTone = $combined >= 70 ? 'text-green' : ($combined >= 55 ? 'text-amber' : 'text-text-mid');

                            // Position label for leg A, NFL always QB, MLB uses the player's position.
                            $labelA = $copy['leg_a'] ?: strtoupper((string) ($legA['position'] ?? ''));
                            // Position label for leg B, NFL uses the player's position (WR/TE), MLB uses leg_b fallback.
                            $labelB = $copy['leg_b'] ?: strtoupper((string) ($legB['position'] ?? ''));
                        @endphp
                        <article class="rounded-r12 border border-border-soft bg-slate/50 p-3">
                            <div class="flex items-center justify-between mb-2">
                                <span class="font-mono text-nano uppercase text-text-dim tracking-widest">
                                    {{ $stack['game'] }}
                                </span>
                                <span class="font-mono text-mono-md {{ $comboTone }}">{{ $combined }}</span>
                            </div>
                            <div class="space-y-1.5">
                                <div class="flex items-center justify-between gap-2 text-meta">
                                    <span class="truncate text-text">
                                        @if($labelA !== '')
                                            <span class="font-mono text-nano text-text-dim">{{ $labelA }}</span>
                                        @endif
                                        {{ $legA['name'] ?? '-' }}
                                    </span>
                                    <span class="font-mono text-mono-sm text-text-mid shrink-0">{{ $aScore }}</span>
                                </div>
                                <div class="flex items-center justify-between gap-2 text-meta">
                                    <span class="truncate text-text">
                                        @if($labelB !== '')
                                            <span class="font-mono text-nano text-text-dim">{{ $labelB }}</span>
                                        @endif
                                        {{ $legB['name'] ?? '-' }}
                                    </span>
                                    <span class="font-mono text-mono-sm text-text-mid shrink-0">{{ $bScore }}</span>
                                </div>
                            </div>
                            <div class="mt-2 pt-2 border-t border-border-soft text-nano uppercase tracking-widest text-text-dim">
                                {{ $stack['reason'] }}
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- =================================================================
             TONIGHT'S TOP FLAGS, cross-game leaderboard.
             Top 10 picks across the entire slate, sorted by HR Score.
             Each card carries the flat-index for the drawer, so tapping
             ANALYSIS here opens the same drawer as the game-view twin.
             ================================================================= --}}
        @php $topPicks = $this->topPicks; @endphp
        @if (! empty($topPicks))
            <section class="top-picks-stage px-6 space-y-3" data-search-section="top-picks">

                {{-- Ambient colored orbs drift behind the leaderboard. --}}
                <div class="orb-layer" aria-hidden="true">
                    <span class="orb a"></span>
                    <span class="orb b"></span>
                    <span class="orb c"></span>
                </div>

                {{-- Floating dust motes rise through the leaderboard area.
                     Positions + delays are staggered so they scatter naturally.
                     Gold motes cluster near the top where #1 lives. --}}
                <div class="mote-field" aria-hidden="true">
                    <span class="mote gold" style="left:  8%;  animation-delay:  0s;   animation-duration: 18s;"></span>
                    <span class="mote"      style="left: 22%;  animation-delay:  3s;   animation-duration: 22s;"></span>
                    <span class="mote gold" style="left: 34%;  animation-delay:  6s;   animation-duration: 19s;"></span>
                    <span class="mote"      style="left: 48%;  animation-delay:  1s;   animation-duration: 24s;"></span>
                    <span class="mote"      style="left: 61%;  animation-delay:  9s;   animation-duration: 21s;"></span>
                    <span class="mote gold" style="left: 73%;  animation-delay: 12s;  animation-duration: 20s;"></span>
                    <span class="mote"      style="left: 82%;  animation-delay:  4s;   animation-duration: 26s;"></span>
                    <span class="mote"      style="left: 92%;  animation-delay: 14s;  animation-duration: 23s;"></span>
                </div>

                <div class="top-picks-content space-y-3">

                <div class="flex items-baseline justify-between gap-3">
                    <div class="min-w-0">
                        <x-eyebrow color="green">Top Picks</x-eyebrow>
                        <div class="text-card text-text mt-1 truncate">{{ $topPicksSubtitle }}</div>
                    </div>
                    <div class="min-w-0 text-nano uppercase text-text-dim tracking-widest whitespace-nowrap shrink-0">
                        {{ $topPicksRankedBy }}
                    </div>
                </div>

                {{-- Today's three: the slate pre-sorted into one pick per
                     appetite, so nobody has to compare 20 "elite" cards. --}}
                @php $slateLabels = $this->slateLabels; @endphp
                @if (! empty($slateLabels))
                    <div class="grid gap-2 sm:grid-cols-3" aria-label="Today's three">
                        @foreach ($slateLabels as $lp)
                            @php
                                $li = $lp['insight'];
                                $lLabel = $li['label'];
                                $lTone = match ($lLabel) {
                                    'LOCK'  => 'border-green/50 text-green',
                                    'CHALK' => 'border-amber/40 text-amber',
                                    default => 'border-text-dim/50 text-text',
                                };
                                $lBlurb = match ($lLabel) {
                                    'LOCK'  => 'Best chance with 4+ signals agreeing',
                                    'CHALK' => 'Best raw chance on the slate',
                                    default => 'Long shot the signals love',
                                };
                            @endphp
                            <button type="button"
                                    wire:click="analyze({{ (int) $lp['_flatIndex'] }})"
                                    class="text-left rounded-r10 border bg-slate/60 px-3 py-2.5 hover:bg-slate-mid/40 transition-colors
                                           focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green {{ explode(' ', $lTone)[0] }}">
                                <div class="flex items-center justify-between gap-2">
                                    <span class="text-nano font-bold uppercase tracking-widest {{ explode(' ', $lTone)[1] }}">{{ $lLabel }}</span>
                                    <span class="font-mono text-mono-lg leading-none tabular-nums text-text">{{ (int) round($li['prob'] * 100) }}%</span>
                                </div>
                                <div class="mt-1 text-card text-text font-semibold truncate">{{ $lp['name'] ?? '' }}</div>
                                <div class="text-nano uppercase tracking-widest text-text-dim truncate">
                                    <span class="font-mono">{{ $lp['team'] ?? '' }}</span> · {{ $lp['position'] ?? '' }} · {{ $lBlurb }}
                                </div>
                                @if (! empty($li['verdict']))
                                    <div class="mt-1.5 text-nano text-text-mid leading-snug line-clamp-2">{{ $li['verdict'] }}</div>
                                @endif
                            </button>
                        @endforeach
                    </div>
                @endif

                {{-- One leg per game: ready-made 3- and 4-leg parlays from
                     each game's best leg, plus the user's own starred slip. --}}
                @php $gameParlays = $this->gameParlays; $mySlip = $this->mySlip; $parlayPool = $this->parlayPool; @endphp
                @if (! empty($gameParlays) || $mySlip !== null)
                    @php
                        $poolGames = $parlayPool['games'];
                        $watchedSet = array_flip($this->watchedKeys);
                        $slipCount = count($mySlip['legs'] ?? []);
                        $firstTab = $slipCount > 0 ? 'mine' : (string) (array_key_first($gameParlays) ?? 'mine');
                    @endphp
                    <div x-data="{ tab: '{{ $firstTab }}' }"
                         class="rounded-r10 border border-border-soft bg-slate/60 px-3 py-3"
                         aria-label="Parlay builder, one leg per game">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <div>
                                <div class="text-nano font-bold uppercase tracking-widest text-green">Parlay · one leg per game</div>
                                <div class="text-nano text-text-dim mt-0.5">
                                    Scanned all {{ count($poolGames) }} {{ count($poolGames) === 1 ? 'game' : 'games' }} on the slate, then took the strongest
                                </div>
                            </div>
                            <div class="inline-flex rounded-r7 border border-border-soft overflow-hidden" role="tablist">
                                @foreach ($gameParlays as $n => $gp)
                                    <button type="button" role="tab" @click="tab = '{{ $n }}'"
                                            :class="tab === '{{ $n }}' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                                            class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest">{{ $n }} legs</button>
                                @endforeach
                                @if (count($poolGames) > 0)
                                    <button type="button" role="tab" @click="tab = 'all'"
                                            :class="tab === 'all' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                                            class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest border-l border-border-soft">All games ({{ count($poolGames) }})</button>
                                @endif
                                <button type="button" role="tab" @click="tab = 'mine'"
                                        :class="tab === 'mine' ? 'bg-green/15 text-green' : 'text-text-mid hover:text-text'"
                                        class="px-2.5 py-1 text-nano font-semibold uppercase tracking-widest border-l border-border-soft">My slip ({{ $slipCount }})</button>
                            </div>
                        </div>

                        @foreach ($gameParlays as $n => $gp)
                            <div x-show="tab === '{{ $n }}'" @if ($n !== $firstTab) x-cloak @endif class="mt-3">
                                <ol class="space-y-1.5">
                                    @foreach ($gp['games'] as $g)
                                        @php $b = $g['best']; $a = $g['alt']; @endphp
                                        <li class="rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                                            <div class="flex items-center justify-between gap-2">
                                                <button type="button" wire:click="analyze({{ (int) $b['_flatIndex'] }})" class="min-w-0 text-left">
                                                    <div class="font-mono text-mono-xs text-text-dim">{{ $b['_matchup'] }}@if ($g['started'] ?? false) <span class="ml-1 font-sans text-nano font-bold uppercase tracking-widest text-amber">Started</span>@endif</div>
                                                    <div class="text-card text-text font-semibold truncate">{{ $b['name'] ?? '' }}
                                                        <span class="text-nano font-normal uppercase tracking-widest text-text-dim">{{ $b['team'] ?? '' }} · {{ $b['position'] ?? '' }}</span>
                                                    </div>
                                                </button>
                                                <div class="flex items-center gap-2 shrink-0">
                                                    <span class="text-nano font-semibold uppercase tracking-widest {{ ($b['insight']['risk'] ?? '') === 'SAFE' ? 'text-green' : 'text-amber' }}">{{ $b['insight']['risk'] ?? '' }}</span>
                                                    <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($b['insight']['prob'] * 100) }}%</span>
                                                </div>
                                            </div>
                                            @if ($a)
                                                <button type="button" wire:click="analyze({{ (int) $a['_flatIndex'] }})"
                                                        class="mt-1 text-nano text-text-dim hover:text-text-mid text-left">
                                                    Swap: {{ $a['name'] ?? '' }} <span class="font-mono">{{ (int) round($a['insight']['prob'] * 100) }}%</span>
                                                </button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                                <div class="mt-2.5 flex items-baseline justify-between gap-2 flex-wrap">
                                    <div class="text-meta text-text-strong">
                                        All {{ $n }} hit
                                        <span class="font-mono text-mono-lg text-green tabular-nums">{{ number_format($gp['prob'] * 100, 1) }}%</span>
                                    </div>
                                    <div class="font-mono text-mono-xs text-text-dim">
                                        Fair <span class="text-text">{{ $gp['fair'] }}</span> · take it if your book pays more
                                    </div>
                                </div>
                            </div>
                        @endforeach

                        @if (count($poolGames) > 0)
                            <div x-show="tab === 'all'" x-cloak class="mt-3">
                                <div class="text-nano text-text-dim mb-2">Best leg in every game, strongest first. Star any to build your own slip.</div>
                                <ol class="space-y-1.5">
                                    @foreach ($poolGames as $rank => $g)
                                        @php $b = $g['best']; $a = $g['alt']; @endphp
                                        <li class="rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                                            <div class="flex items-center justify-between gap-2">
                                                <div class="flex items-center gap-2 min-w-0">
                                                    <span class="font-mono text-mono-xs text-text-dim w-5 shrink-0 tabular-nums">{{ $rank + 1 }}</span>
                                                    <button type="button" wire:click="analyze({{ (int) $b['_flatIndex'] }})" class="min-w-0 text-left">
                                                        <div class="font-mono text-mono-xs text-text-dim">{{ $b['_matchup'] }}@if ($g['started'] ?? false) <span class="ml-1 font-sans text-nano font-bold uppercase tracking-widest text-amber">Started</span>@endif</div>
                                                        <div class="text-card text-text font-semibold truncate">{{ $b['name'] ?? '' }}
                                                            <span class="text-nano font-normal uppercase tracking-widest text-text-dim">{{ $b['team'] ?? '' }} · {{ $b['position'] ?? '' }}</span>
                                                        </div>
                                                    </button>
                                                </div>
                                                <div class="flex items-center gap-2 shrink-0">
                                                    <span class="text-nano font-semibold uppercase tracking-widest {{ ($b['insight']['risk'] ?? '') === 'SAFE' ? 'text-green' : 'text-amber' }}">{{ $b['insight']['risk'] ?? '' }}</span>
                                                    <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($b['insight']['prob'] * 100) }}%</span>
                                                    @php $starred = isset($watchedSet[$this->sport.'|'.($b['name'] ?? '')]); @endphp
                                                    <button type="button" wire:click="toggleWatch({{ (int) $b['_gameIndex'] }}, {{ (int) $b['_playerIndex'] }})"
                                                            class="px-1 text-meta {{ $starred ? 'text-amber' : 'text-text-dim hover:text-amber' }}"
                                                            aria-label="{{ $starred ? 'Remove' : 'Add' }} {{ $b['name'] ?? '' }} {{ $starred ? 'from' : 'to' }} slip">{{ $starred ? '★' : '☆' }}</button>
                                                </div>
                                            </div>
                                            @if ($a)
                                                @php $altStarred = isset($watchedSet[$this->sport.'|'.($a['name'] ?? '')]); @endphp
                                                <div class="mt-1 pl-7 flex items-center gap-2 text-nano text-text-dim">
                                                    <button type="button" wire:click="analyze({{ (int) $a['_flatIndex'] }})" class="hover:text-text-mid text-left">
                                                        Swap: {{ $a['name'] ?? '' }} <span class="font-mono">{{ (int) round($a['insight']['prob'] * 100) }}%</span>
                                                    </button>
                                                    <button type="button" wire:click="toggleWatch({{ (int) $a['_gameIndex'] }}, {{ (int) $a['_playerIndex'] }})"
                                                            class="{{ $altStarred ? 'text-amber' : 'hover:text-amber' }}"
                                                            aria-label="{{ $altStarred ? 'Remove' : 'Add' }} {{ $a['name'] ?? '' }} {{ $altStarred ? 'from' : 'to' }} slip">{{ $altStarred ? '★' : '☆' }}</button>
                                                </div>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            </div>
                        @endif

                        <div x-show="tab === 'mine'" @if ($firstTab !== 'mine') x-cloak @endif class="mt-3">
                            @if ($slipCount === 0)
                                <div class="text-meta text-text-mid">
                                    Tap the star on any pick to add it here. Take one player per game and your combined chance shows up live.
                                </div>
                            @else
                                <ol class="space-y-1.5">
                                    @foreach ($mySlip['legs'] as $leg)
                                        <li class="flex items-center justify-between gap-2 rounded-r7 bg-slate-mid/40 px-2.5 py-2">
                                            <button type="button" wire:click="analyze({{ (int) $leg['_flatIndex'] }})" class="min-w-0 text-left">
                                                <div class="font-mono text-mono-xs text-text-dim">{{ $leg['_matchup'] }}</div>
                                                <div class="text-card text-text font-semibold truncate">{{ $leg['name'] ?? '' }}
                                                    @if (($leg['insight']['leg'] ?? null) === 'BEST')
                                                        <span class="text-nano font-bold uppercase tracking-widest text-green">Best leg</span>
                                                    @endif
                                                </div>
                                            </button>
                                            <div class="flex items-center gap-2 shrink-0">
                                                <span class="font-mono text-mono-lg tabular-nums text-text">{{ (int) round($leg['insight']['prob'] * 100) }}%</span>
                                                <button type="button" wire:click="toggleWatch({{ (int) $leg['_gameIndex'] }}, {{ (int) $leg['_playerIndex'] }})"
                                                        class="text-text-dim hover:text-red text-meta px-1" aria-label="Remove {{ $leg['name'] ?? '' }} from slip">&times;</button>
                                            </div>
                                        </li>
                                    @endforeach
                                </ol>
                                @if ($mySlip['same_game'])
                                    <div class="mt-2 text-nano text-amber">
                                        Two legs share a game. Their outcomes are linked, so the real chance and your book's price will differ from this estimate.
                                    </div>
                                @endif
                                <div class="mt-2.5 flex items-baseline justify-between gap-2 flex-wrap">
                                    <div class="text-meta text-text-strong">
                                        All {{ $slipCount }} hit
                                        <span class="font-mono text-mono-lg text-green tabular-nums">{{ number_format($mySlip['prob'] * 100, $mySlip['prob'] >= 0.1 ? 0 : 1) }}%</span>
                                    </div>
                                    <div class="font-mono text-mono-xs text-text-dim">
                                        Fair <span class="text-text">{{ $mySlip['fair'] }}</span> · take it if your book pays more
                                    </div>
                                </div>
                            @endif
                        </div>
                    </div>
                @endif

                @php $modelRecord = $this->modelRecord; @endphp
                @if (! empty($modelRecord))
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1 px-1 font-mono text-mono-xs text-text-mid tracking-[0.04em]"
                         aria-label="Model record by tier, last 90 days">
                        <span class="text-nano uppercase tracking-widest text-text-dim font-sans">Model record · 90d</span>
                        @foreach ($modelRecord as $tierName => $rec)
                            <span>
                                <span class="uppercase">{{ $tierName }}</span>
                                <span class="{{ $tierName === 'elite' ? 'text-green' : ($tierName === 'target' ? 'text-amber' : 'text-text') }}">{{ (int) round($rec['rate'] * 100) }}%</span>
                                <span class="text-text-dim">({{ $rec['hits'] }}/{{ $rec['samples'] }})</span>
                            </span>
                        @endforeach
                    </div>
                @endif

                <div class="space-y-3">
                    @foreach ($topPicks as $topPick)
                        @php
                            $rank      = $topPick['_rank'] ?? null;
                            $flatIdx   = $topPick['_flatIndex'] ?? 0;
                            $topGame   = $topPick['_game'] ?? [];
                            $topKey    = 'top-'.$sport.'-'.$flatIdx.'-'.($topPick['name'] ?? '');

                            // Medal derives from the VISIBLE rank, not from
                            // the pre-stamped hrScore/tdScore.medal field,
                            // that was assigned by the service at slate-build
                            // time and can drift out of sync with Livewire's
                            // topPicks() re-sort (tie-breakers, filter state).
                            // Whatever the user sees as "01" is always gold.
                            $medalType = match ((int) $rank) {
                                1 => 'gold',
                                2 => 'silver',
                                3 => 'bronze',
                                default => null,
                            };
                            // Rank rail styling, podium + confidence-tier hybrid.
                            //   1-3: classic gold / silver / bronze medals.
                            //   4-8: inherit the pick's own score tier
                            //        (elite / target / watch / avoid) so the
                            //        rail's color matches what the card
                            //        already communicates via its ring. No
                            //        arbitrary gemstone metaphor.
                            //
                            // HEX arbitrary values everywhere so the app's
                            // custom `slate` token can't collide with
                            // Tailwind's default palette.
                            $pickTier = $topPick['hrScore']['tier']
                                      ?? $topPick['tdScore']['tier']
                                      ?? $topPick['goalScore']['tier']
                                      ?? $topPick['nbaScore']['tier']
                                      ?? 'watch';

                            $tierKey = match (true) {
                                (int) $rank === 1 => 'gold',
                                (int) $rank === 2 => 'silver',
                                (int) $rank === 3 => 'bronze',
                                default           => $pickTier, // elite | target | watch | avoid
                            };

                            [$rankGradient, $rankLabel, $accentBar, $labelHex] = match ($tierKey) {
                                'gold'   => ['from-[#FDE047] via-[#FACC15] to-[#F59E0B]', 'Top Lock', 'bg-gradient-to-b from-[#FACC15] to-[#F59E0B]', '#FACC15'],
                                'silver' => ['from-[#E5E7EB] via-[#CBD5E1] to-[#94A3B8]', 'Elite',    'bg-gradient-to-b from-[#CBD5E1] to-[#94A3B8]', '#CBD5E1'],
                                'bronze' => ['from-[#E5B77A] via-[#B87333] to-[#6B3410]', 'Elite',    'bg-gradient-to-b from-[#B87333] to-[#6B3410]', '#B87333'],
                                'elite'  => ['from-[#6EE7B7] via-[#10B981] to-[#047857]', 'Elite',    'bg-gradient-to-b from-[#10B981] to-[#047857]', '#10B981'],
                                'target' => ['from-[#FDE68A] via-[#F59E0B] to-[#B45309]', 'Target',   'bg-gradient-to-b from-[#F59E0B] to-[#B45309]', '#F59E0B'],
                                'watch'  => ['from-[#94A3B8] via-[#64748B] to-[#334155]', 'Watch',    'bg-slate-mid',                                 '#94A3B8'],
                                'avoid'  => ['from-[#FCA5A5] via-[#EF4444] to-[#7F1D1D]', 'Avoid',    'bg-gradient-to-b from-[#EF4444] to-[#7F1D1D]', '#F87171'],
                                default  => ['from-[#94A3B8] via-[#64748B] to-[#334155]', 'Watch',    'bg-slate-mid',                                 '#94A3B8'],
                            };

                            $isTopEight = true; // every row is one of the top 8, SR always announces
                        @endphp

                        {{-- Leaderboard row = rank RAIL (left) + hr-pick-card (right).
                             The rail is a dedicated column with a giant gradient rank
                             number and a tier label. Top 3 get a real glow + gradient
                             ribbon; 4-10 get the green ScoutEdge accent so they still
                             read as "ranked" without hijacking the podium colors.

                             .today-fade-up + inline animation-delay = staggered entry. --}}
                        <div wire:key="{{ $topKey }}"
                             class="today-fade-up flex items-stretch gap-3 group"
                             style="animation-delay: {{ min(($rank ?? 1) - 1, 9) * 60 }}ms">

                            {{-- RANK RAIL --}}
                            <div class="relative flex-shrink-0 w-16 sm:w-20 flex flex-col items-center justify-center py-3">
                                {{-- Big gradient rank number. Gold (#1) gets the
                                     shine-sweep keyframe, silver/bronze stay static
                                     so the podium reads as a hierarchy, not chaos. --}}
                                <div class="text-mono font-bold leading-none tracking-tighter
                                            text-[2.75rem] sm:text-[3.25rem]
                                            transition-transform group-hover:scale-105
                                            @if($medalType === 'gold') rank-shine-gold
                                            @else text-transparent bg-clip-text bg-gradient-to-b {{ $rankGradient }}
                                            @endif"
                                     aria-hidden="true">
                                    {{ str_pad((string) $rank, 2, '0', STR_PAD_LEFT) }}
                                </div>

                                {{-- Tier label under the number. Color mirrors the
                                     gradient's mid-tone (see $labelHex up top). --}}
                                <div class="text-nano uppercase tracking-widest mt-1"
                                     style="color: {{ $labelHex }};">
                                    {{ $rankLabel }}
                                </div>

                                {{-- Vertical accent line on the right edge of the rail
                                    , gradient matches the podium/gemstone tier. --}}
                                <div class="absolute top-2 bottom-2 right-0 w-[3px] rounded-full {{ $accentBar }} opacity-70"></div>

                                {{-- Screen-reader-only rank announcement --}}
                                <span class="sr-only">Rank {{ $rank }}{{ $isTopEight ? ', '.$rankLabel : '' }}</span>
                            </div>

                            {{-- PICK CARD, route to the sport-matched variant.
                                 The #1 gold pick gets wrapped in a rotating conic
                                 gradient border so the podium leader visually pulls
                                 the eye. Silver / bronze / green ranks render the
                                 card directly without the ring wrapper. --}}
                            @php
                                // Game index + post-filter player index are
                                // pre-stamped by Today::topPicks so the star
                                // button can call toggleWatch(gameIdx, playerIdx)
                                // against the SAME pick the user sees.
                                $topGameIdx   = $topPick['_gameIndex']        ?? null;
                                $topPlayerIdx = $topPick['_watchPlayerIndex'] ?? null;
                            @endphp
                            <div class="flex-1 min-w-0">
                                @if($medalType === 'gold')
                                    <div class="top-pick-ring">
                                        <div class="top-pick-ring-inner">
                                            @if($isNfl)
                                                <x-td-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                            @elseif($isNhl)
                                                <x-nhl-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                            @elseif($isNba)
                                                <x-nba-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                            @else
                                                <x-hr-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    @if($isNfl)
                                        <x-td-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                    @elseif($isNhl)
                                        <x-nhl-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                    @elseif($isNba)
                                        <x-nba-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                    @else
                                        <x-hr-pick-card :item="$topPick" :game="$topGame" :item-index="$flatIdx" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$topGameIdx" :player-index="$topPlayerIdx" />
                                    @endif
                                @endif
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="pt-2 border-t border-border-soft/50">
                    <div class="text-nano uppercase text-text-dim tracking-widest text-center">
                        Full slate below · grouped by game
                    </div>
                </div>

                </div> {{-- /top-picks-content --}}
            </section>
        @endif

        {{-- =================================================================
             Game-grouped list, one section per game.
             Each game renders <x-game-header-card /> then a stack of
             <x-hr-pick-card /> for its filtered/sorted picks.
             ================================================================= --}}
        <div class="space-y-6 px-6">
            @foreach ($slate as $game)
                @php
                    $players = $game['players'] ?? [];
                    // Apply the NFL prop-market filter, hides pass-catchers
                    // on the RUSH YDS tab and vice versa.
                    if ($sport === 'NFL') {
                        $players = $this->playersForCurrentMarket($players);
                    }
                    $gameKey = 'game-'.$sport.'-'.($game['game_id'] ?? $loop->index);
                @endphp

                <section wire:key="{{ $gameKey }}"
                         data-search-section="game"
                         class="today-fade-up rounded-r14 border border-border-soft bg-slate/30 overflow-hidden"
                         style="animation-delay: {{ min($loop->index, 15) * 40 }}ms">

                    @if($isNfl)
                        <x-nfl-game-header-card :game="$game" />
                    @elseif($isNhl)
                        <x-nhl-game-header-card :game="$game" />
                    @elseif($isNba)
                        <x-nba-game-header-card :game="$game" />
                    @else
                        <x-game-header-card :game="$game" />
                    @endif

                    {{-- NHL Power-Play Units strip, surfaces PP1/PP2 units
                         + proxy xG/60 per team between the game header and
                         the players list. Null units hide silently.
                         See NhlPowerPlayUnitsService for the proxy note. --}}
                    @if($isNhl && is_array($game['pp_units'] ?? null))
                        <x-nhl-pp-units-strip :units="$game['pp_units']"
                                              :home-team="$game['home_team'] ?? ''"
                                              :away-team="$game['away_team'] ?? ''" />
                    @endif

                    @if(empty($players))
                        <div class="px-4 py-6 text-center">
                            <div class="text-eyebrow uppercase text-text-dim tracking-widest">
                                No picks match filter
                            </div>
                            <div class="text-meta text-text-mid mt-1">
                                Lower the min score to see more.
                            </div>
                        </div>
                    @else
                        <div class="p-3 space-y-3">
                            @foreach ($players as $player)
                                @php
                                    $playerKey = 'pick-'.$sport.'-'.$flatIndex.'-'.($player['name'] ?? '');
                                    // $loop->parent references the outer games
                                    // loop; $loop->index is the post-filter
                                    // player index inside this game. Both are
                                    // the shape toggleWatch resolves against.
                                    $watchGameIdx   = $loop->parent->index;
                                    $watchPlayerIdx = $loop->index;
                                @endphp
                                <div wire:key="{{ $playerKey }}">
                                    @if($isNfl)
                                        <x-td-pick-card :item="$player" :game="$game" :item-index="$flatIndex" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$watchGameIdx" :player-index="$watchPlayerIdx" />
                                    @elseif($isNhl)
                                        <x-nhl-pick-card :item="$player" :game="$game" :item-index="$flatIndex" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$watchGameIdx" :player-index="$watchPlayerIdx" />
                                    @elseif($isNba)
                                        <x-nba-pick-card :item="$player" :game="$game" :item-index="$flatIndex" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$watchGameIdx" :player-index="$watchPlayerIdx" />
                                    @else
                                        <x-hr-pick-card :item="$player" :game="$game" :item-index="$flatIndex" :sport="$sport" :watched-keys="$watchedKeys" :game-index="$watchGameIdx" :player-index="$watchPlayerIdx" />
                                    @endif
                                </div>
                                @php $flatIndex++; @endphp
                            @endforeach
                        </div>
                    @endif
                </section>
            @endforeach
        </div>
        @endif

    </div> {{-- /wire:loading.delay.long.remove wrapper --}}

    {{-- =====================================================================
         Analysis drawer, slide-in receipts for the pick currently under
         analyze(). Rendered only when the Livewire component has an open
         pick; the drawer itself owns close-on-ESC / close-on-backdrop.
         ===================================================================== --}}
    @if ($this->analyzingItem)
        <x-pick-analysis-drawer :item="$this->analyzingItem" />
    @endif
</div>
</div>
