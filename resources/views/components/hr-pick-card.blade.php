@props([
    'item'        => [],   // slate player row (see TodaySlateService docblock + Agent 1 hrScore)
    'game'        => [],   // enclosing game context (starter_away, starter_away_mlb_id, etc.)
    'itemIndex'   => 0,    // stable index used to key the ANALYSIS drawer (Agent 3)
    'sport'       => 'MLB',// sport code — needed to key the watchlist set
    'watchedKeys' => [],   // array<"SPORT|player_name"> of today's starred picks
    'gameIndex'   => null, // optional — game index for toggleWatch
    'playerIndex' => null, // optional — post-filter player index within the game
])

@php
    use App\Support\MlbAssets;

    $name     = (string) ($item['name'] ?? 'Unknown');
    $team     = (string) ($item['team'] ?? '');
    $position = $item['position'] ?? null;
    $mlbId    = $item['mlb_id'] ?? null;
    $headshot = MlbAssets::headshot(is_numeric($mlbId) ? (int) $mlbId : null);
    $initials = MlbAssets::initials($name);

    // Agent 1's HrScore payload — may not exist yet during rollout. Handle
    // both shapes so the card renders correctly against the current slate.
    $hr        = $item['hrScore'] ?? [];
    $score     = $hr['score']       ?? null;
    $tier      = $hr['tier']        ?? null;
    $medal     = $hr['medal']       ?? null;
    $recentHr  = $hr['recentHr']    ?? null;
    $splitOps  = $hr['splitOps']    ?? null;
    $pitcherTag = $hr['pitcherTag'] ?? 'NEUTRAL';

    // Fallback score derived from the legacy probability_score when Agent 1
    // hasn't shipped yet. Keeps the card visually complete during migration.
    if ($score === null && isset($item['probability_score']) && is_numeric($item['probability_score'])) {
        $score = (int) round(((float) $item['probability_score']) * 100);
    }

    // Opposing pitcher (visible on the hitter's line). Home hitters face the
    // AWAY starter; away hitters face the HOME starter. Pick the right one by
    // comparing this hitter's team code to the game's home_team.
    $homeTeamCode = strtoupper((string) ($game['home_team'] ?? ''));
    $batterTeamCode = strtoupper((string) $team);
    $batterIsHome = $homeTeamCode !== '' && $batterTeamCode === $homeTeamCode;

    if ($batterIsHome) {
        $oppPitcherName = $game['starter_away']        ?? null;
        $oppPitcherHand = $game['starter_away_hand']   ?? null;
        $oppPitcherId   = $game['starter_away_mlb_id'] ?? null;
        $pitcherHr9     = $game['starter_away_hr9']    ?? null;
    } else {
        $oppPitcherName = $game['starter_home']        ?? null;
        $oppPitcherHand = $game['starter_home_hand']   ?? null;
        $oppPitcherId   = $game['starter_home_mlb_id'] ?? null;
        $pitcherHr9     = $game['starter_home_hr9']    ?? null;
    }
    $oppHeadshot = MlbAssets::headshot(is_numeric($oppPitcherId) ? (int) $oppPitcherId : null);

    // Tier ring: elite = green glow, target = amber, watch = dim, avoid = red.
    $tierRing = match($tier) {
        'elite'  => 'ring-2 ring-green/50',
        'target' => 'ring-2 ring-amber/40',
        'avoid'  => 'ring-2 ring-red/40',
        default  => 'ring-1 ring-border-soft',
    };

    // Score tint mirrors the tier.
    $scoreTone = match(true) {
        $tier === 'elite',  is_numeric($score) && $score >= 80 => 'text-green',
        $tier === 'target', is_numeric($score) && $score >= 60 => 'text-amber',
        $tier === 'avoid',  is_numeric($score) && $score < 40  => 'text-red',
        default => 'text-text',
    };

    // Confirmed lineup badge state.
    //   · lineup_spot is an int 1-9 → hitter is IN the confirmed lineup;
    //     show the green LOCKED pill with the batting-order slot.
    //   · lineup_confirmed on the enclosing game is true but lineup_spot
    //     is null → the clubhouse posted a lineup and this hitter is NOT
    //     in it (defense-in-depth — filterToLineup should already have
    //     dropped them). Show the amber warning pill so a stale card
    //     never lies about a benched hitter.
    //   · lineup_confirmed is false → lineup not posted yet; no pill,
    //     the card stays quiet.
    $lineupSpotConfirmed = $item['lineup_spot'] ?? null;
    $lineupPosted = (bool) ($game['lineup_confirmed'] ?? false);

    // Vegas team-implied run total + heat tier. Null when the book hasn't
    // posted a line yet. hot ≥ 5.5, warm 4.5-5.5, cool < 4.5.
    $teamImplied = $item['team_implied'] ?? null;
    $impliedTier = $item['team_implied_tier'] ?? 'unknown';
    $impliedChip = match($impliedTier) {
        'hot'  => 'bg-green/15 text-green border-green/30',
        'warm' => 'bg-amber/15 text-amber border-amber/30',
        'cool' => 'bg-slate-mid/50 text-text-dim border-border-soft',
        default => null,
    };

    // Rank chip — set by Today::topPicks on podium cards; null in
    // game-grouped rendering.
    $rank = $item['_rank'] ?? null;

    // --- DUE and CHEAT CODE (same shape as td-pick-card) ---
    //
    // DUE = hot bat, ordinary score. Proxies:
    //   * recentHr (HRs in last 10 games) ≥ 2 — bat is finding it
    //   * OR splitOps > 0.900 — crushing the platoon
    //   AND score in the target/watch band (40-69) — market not
    //   catching the run yet.
    $isDue = is_numeric($score)
        && $score >= 40 && $score < 70
        && ((is_numeric($recentHr) && (int) $recentHr >= 2)
            || (is_numeric($splitOps) && (float) $splitOps >= 0.900));

    // CHEAT CODE = stacked stack.
    //   +1  elite tier + hot vegas team total
    //   +2  same + hitter's park (park HR index proxied via team code).
    // We don't have parkHrIndex on the payload here; use pitcher_hr9
    // as a fallback proxy: a starter over 1.35 HR/9 is a hitter park
    // in disguise. Cheat Code fires only when the whole stack aligns.
    $cheatCode = null;
    $pitcherHr9Val = is_numeric($pitcherHr9) ? (float) $pitcherHr9 : null;
    if ($tier === 'elite' && $impliedTier === 'hot') {
        $cheatCode = 1;
        if ($pitcherHr9Val !== null && $pitcherHr9Val >= 1.35) {
            $cheatCode = 2;
        }
    }
@endphp

<article
    class="hr-pick-card group relative rounded-r14 bg-slate/60 border border-border-soft {{ $tierRing }}
           p-4 transition-all duration-300 ease-out
           hover:-translate-y-0.5 hover:border-green/25 hover:bg-slate/80
           hover:shadow-[0_8px_28px_-12px_rgba(0,255,135,0.25)]
           focus-within:border-green/40"
    aria-label="{{ $name }} home-run pick"
>
    {{-- Row 1: rank | headshot | identity | medal ------------------------- --}}
    <div class="flex items-start gap-3">

        {{-- Big rank digit — podium context only. Anchors the row so the
             leaderboard reads like a scoreboard rather than a list. --}}
        @if(is_numeric($rank))
            <div class="shrink-0 w-10 text-center pt-1" aria-hidden="true">
                <div class="font-mono text-[26px] leading-none font-semibold
                            {{ $rank <= 3 ? 'text-green' : 'text-text-mid' }}
                            tabular-nums">{{ (int) $rank }}</div>
            </div>
        @endif

        {{-- Batter headshot (or initials fallback). Lazy-loaded so a 15-game
             slate doesn't fire 200+ CDN requests on first paint. --}}
        <div class="shrink-0">
            @if($headshot)
                <img
                    src="{{ $headshot }}"
                    alt="{{ $name }}"
                    width="56" height="56"
                    loading="lazy"
                    class="w-14 h-14 rounded-full bg-slate-mid object-cover border border-border-soft"
                />
            @else
                <div
                    class="w-14 h-14 rounded-full bg-slate-mid flex items-center justify-center
                           border border-border-soft"
                    aria-label="{{ $name }} initials"
                >
                    <span class="font-mono text-mono-lg text-text-mid">{{ $initials }}</span>
                </div>
            @endif
        </div>

        {{-- Identity + medal --}}
        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                    <div class="text-card text-text font-semibold tracking-tight truncate">
                        {{ $name }}
                    </div>
                    <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                        <span class="text-eyebrow uppercase text-text-mid tracking-widest">
                            {{ $team }}@if($position) · {{ $position }}@endif
                        </span>

                        {{-- Confirmed lineup badge — see phpblock above for state matrix. --}}
                        @if(is_numeric($lineupSpotConfirmed))
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-green/15 text-green border border-green/30"
                                aria-label="Confirmed in batting lineup, spot {{ (int) $lineupSpotConfirmed }}"
                                title="Confirmed in the starting lineup"
                            >
                                <span aria-hidden="true">&#128274;</span>
                                <span>Batting {{ (int) $lineupSpotConfirmed }}</span>
                            </span>
                        @elseif($lineupPosted)
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-amber/15 text-amber border border-amber/30"
                                aria-label="Not in the confirmed lineup"
                                title="Not in the confirmed lineup posted for this game"
                            >
                                <span aria-hidden="true">?</span>
                                <span>Not in lineup</span>
                            </span>
                        @endif

                        {{-- Vegas implied-run-total chip. Only shows when the
                             book has posted a line for this game. Hot (≥5.5)
                             green; warm (4.5-5.5) amber; cool (<4.5) dim
                             slate. Anchors the whole pick — a good hitter on
                             a 3.5-implied team is worse EV than an average
                             hitter on a 6.5-implied team. --}}
                        @if(is_numeric($teamImplied) && $impliedChip !== null)
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       border {{ $impliedChip }}"
                                aria-label="Team implied run total {{ number_format((float) $teamImplied, 1) }}"
                                title="Vegas implied runs — {{ strtoupper($impliedTier) }} spot"
                            >
                                <span aria-hidden="true">&#x25B2;</span>
                                <span>{{ number_format((float) $teamImplied, 1) }} imp</span>
                            </span>
                        @endif

                        {{-- DUE — hot bat that hasn't scored elite yet. --}}
                        @if($isDue)
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-amber/15 text-amber border border-amber/40"
                                aria-label="Bat is hot but score has not caught up"
                                title="Recent HR ≥ 2 or split OPS ≥ .900 with target/watch score — market may lag"
                            >
                                DUE
                            </span>
                        @endif

                        {{-- CHEAT CODE — elite + hot vegas (+2 layers a
                             homer-prone pitcher on top). --}}
                        @if($cheatCode !== null)
                            <span
                                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-r7
                                       text-nano font-bold uppercase tracking-widest
                                       bg-green/20 text-green border border-green/50
                                       shadow-[0_0_12px_-6px_rgba(0,255,135,0.6)]"
                                aria-label="Cheat code stack, level {{ $cheatCode }}"
                                title="Elite tier + hot Vegas total{{ $cheatCode >= 2 ? ' + homer-prone starter' : '' }}"
                            >
                                <span aria-hidden="true">&#x25C6;</span>
                                <span>Cheat Code +{{ $cheatCode }}</span>
                            </span>
                        @endif
                    </div>
                </div>

                @if($medal)
                    <x-pick-medal :type="$medal" class="shrink-0" />
                @endif
            </div>

            {{-- vs Pitcher line (headshot mini + name + hand pill) --}}
            @if($oppPitcherName)
                <div class="mt-2 flex items-center gap-2">
                    <span class="text-nano uppercase tracking-widest text-text-dim">vs</span>
                    @if($oppHeadshot)
                        <img
                            src="{{ $oppHeadshot }}"
                            alt="{{ $oppPitcherName }}"
                            width="20" height="20"
                            loading="lazy"
                            class="w-5 h-5 rounded-full bg-slate-mid object-cover border border-border-soft"
                        />
                    @endif
                    <span class="text-meta text-text-strong truncate">{{ $oppPitcherName }}</span>
                    @if($oppPitcherHand)
                        <span class="inline-flex items-center px-1.5 rounded-r7 border text-nano font-semibold
                            {{ $oppPitcherHand === 'L'
                                ? 'text-red border-red/30 bg-red/10'
                                : 'text-text-mid border-border-soft bg-slate-mid/60' }}">
                            {{ $oppPitcherHand }}
                        </span>
                    @endif
                </div>
            @endif

            {{-- Pitcher tag pill --}}
            <div class="mt-2">
                <x-pitcher-tag :type="$pitcherTag" :hr9="$pitcherHr9" />
            </div>
        </div>
    </div>

    {{-- Row 2: stat tiles ------------------------------------------------ --}}
    @php
        $tiles = [];
        if (is_numeric($score)) {
            $tiles[] = [
                'label' => 'Score',
                'value' => (string) (int) $score,
                'sub'   => $tier ? strtoupper((string) $tier) : null,
                'tone'  => $scoreTone,
            ];
        }
        if ($recentHr !== null) {
            $tiles[] = [
                'label' => 'Recent',
                'value' => (string) (int) $recentHr . ' HR',
                'sub'   => 'L10',
                'tone'  => 'text-text',
            ];
        }
        if ($splitOps !== null) {
            $splitBats = strtoupper((string) ($item['batter']['bats'] ?? 'RHP'));
            // Displaying the split as OPS vs the OPPOSING hand.
            $vsHand = $oppPitcherHand ? "vs {$oppPitcherHand}HP" : 'Split';
            $tiles[] = [
                'label' => 'Split',
                'value' => number_format((float) $splitOps, 3),
                'sub'   => $vsHand,
                'tone'  => 'text-text',
            ];
        }
    @endphp

    @if($tiles !== [])
        <div class="mt-3 grid gap-2" style="grid-template-columns: repeat({{ count($tiles) }}, minmax(0, 1fr));">
            @foreach($tiles as $tile)
                @php
                    // Only the SCORE tile on an elite-tier card pulses.
                    $tilePulse = ($tile['label'] === 'Score' && $tier === 'elite');
                @endphp
                <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                    <div class="text-nano uppercase tracking-widest text-text-dim">{{ $tile['label'] }}</div>
                    <div class="mt-1 font-mono text-mono-lg {{ $tile['tone'] }} leading-none {{ $tilePulse ? 'score-elite-pulse' : '' }}">
                        {{ $tile['value'] }}
                    </div>
                    @if(! empty($tile['sub']))
                        <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">
                            {{ $tile['sub'] }}
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    {{-- Fair-odds strip. Turns "78 elite" into a concrete "this is what
         you need to beat" number: model probability from the score, then
         the fair American odds a book would set at that probability. Not
         a live book pull (we don't have a paid feed) — an internally
         calibrated line the bettor uses to shop books. --}}
    @if(is_numeric($score))
        @php
            $modelProb = \App\Support\MoneylineMath::mlbHrProbability((int) $score);
            $fairOdds  = \App\Support\MoneylineMath::probabilityToAmericanOdds($modelProb);
            $modelPct  = number_format($modelProb * 100, 1);
        @endphp
        <div class="mt-2 flex flex-wrap items-center gap-x-2 gap-y-1 font-mono text-mono-xs text-text-mid tracking-[0.04em] px-1"
             aria-label="Model probability and fair odds">
            <span>Model <span class="text-text">{{ $modelPct }}%</span></span>
            <span class="text-slate-edge" aria-hidden="true">&middot;</span>
            <span>Fair <span class="text-text">{{ $fairOdds }}</span></span>
            <span class="text-slate-edge" aria-hidden="true">&middot;</span>
            <span class="text-text-dim">Beat this at your book</span>
        </div>
    @endif

    {{-- Historical Hit-Rate badge. Stamped by
         PickHistoricalRateService on the top-8 ranked picks per sport
         whose (tier, rank-bucket) profile has ≥10 graded SlateSnapshot
         samples in the last 60 days. Silently absent on new sports /
         thin profiles — "no sample" is honest, "0% hit" would lie. --}}
    @if (! empty($item['historical_rate']))
        @php
            $hr      = $item['historical_rate'];
            $rate    = (float) $hr['rate'];
            $samples = (int) $hr['samples'];
            $hits    = (int) $hr['hits'];
            // Fixed thresholds: ≥40% = green edge, 25-40% = amber hold,
            // under 25% = dim grey (keeps your eye on the real winners).
            $histTone = $rate >= 0.40 ? 'text-green'
                : ($rate >= 0.25 ? 'text-amber' : 'text-text-dim');
        @endphp
        <div class="mt-2 px-1 text-nano text-text-mid tracking-wide"
             aria-label="Historical hit rate for picks like this">
            <span class="font-mono {{ $histTone }}">{{ number_format($rate * 100, 0) }}% hit</span>
            <span class="text-text-dim">&middot; {{ $hits }}/{{ $samples }} &middot; last 60d &middot; picks like this</span>
        </div>
    @endif

    {{-- The Read — two-line templated commentary. Only populated on
         the top-5 picks per sport; silently absent elsewhere. --}}
    @if (! empty($item['read']))
        <div class="mt-2 flex flex-col gap-1 text-nano text-text-mid italic px-1" aria-label="Daily read">
            <div>{{ $item['read']['volume_line'] }}</div>
            <div>{{ $item['read']['context_line'] }}</div>
        </div>
    @endif

    {{-- Row 3: legacy top-modifiers (optional) --------------------------- --}}
    @if(! empty($item['top_modifiers']))
        <div class="mt-3 flex flex-wrap items-center gap-1.5">
            @foreach($item['top_modifiers'] as $mod)
                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                    text-nano uppercase tracking-widest
                    bg-slate-mid/70 text-text-mid border border-border-soft">
                    {{ $mod }}
                </span>
            @endforeach
        </div>
    @endif

    {{-- Row 4: action buttons ------------------------------------------- --}}
    <div class="mt-4 flex items-center justify-between gap-2">
        <button
            type="button"
            wire:click="flagPlayer(
                @js($name),
                @js($team),
                @js(is_numeric($mlbId) ? (int) $mlbId : null)
            )"
            class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                text-nano uppercase tracking-widest font-semibold
                bg-green/10 text-green border border-green/30
                hover:bg-green/20 hover:border-green/50
                transition-colors
                focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
            aria-label="Flag {{ $name }}"
        >
            <span aria-hidden="true">+</span>
            <span>Flag</span>
        </button>

        <div class="flex items-center gap-2">
            {{-- Watchlist star — one-click save to /watchlist. Filled green
                 when the pick is on today's watchlist, outline otherwise.
                 Defensively falls back to the outline state when the
                 parent view hasn't passed `gameIndex` / `playerIndex`
                 (card rendered outside Today). --}}
            @php
                $watchKey = strtoupper((string) $sport).'|'.$name;
                $isWatched = in_array($watchKey, is_array($watchedKeys) ? $watchedKeys : [], true);
                $canToggle = $gameIndex !== null && $playerIndex !== null;
            @endphp
            <button
                type="button"
                @if($canToggle) wire:click="toggleWatch({{ (int) $gameIndex }}, {{ (int) $playerIndex }})" @else disabled @endif
                aria-label="{{ $isWatched ? 'Remove '.$name.' from watchlist' : 'Add '.$name.' to watchlist' }}"
                aria-pressed="{{ $isWatched ? 'true' : 'false' }}"
                class="inline-flex items-center justify-center w-9 h-9 rounded-r7 border transition-colors
                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green
                    {{ $isWatched
                        ? 'border-green/50 bg-green/10 text-green hover:bg-green/15'
                        : 'border-border-soft bg-slate/40 text-text-mid hover:text-text hover:border-text-dim/50' }}
                    {{ $canToggle ? '' : 'opacity-50 cursor-not-allowed' }}"
                title="{{ $isWatched ? 'On your watchlist today' : 'Save to today\'s watchlist' }}"
            >
                <svg viewBox="0 0 24 24" class="w-4 h-4" fill="currentColor" aria-hidden="true">
                    <path d="M12 2l3.09 6.26L22 9.27l-5 4.87L18.18 22 12 18.56 5.82 22 7 14.14l-5-4.87 6.91-1.01z"/>
                </svg>
            </button>

            <button
                type="button"
                wire:click="analyze({{ (int) $itemIndex }})"
                class="inline-flex items-center gap-1 px-3 py-1.5 rounded-r7
                    text-nano uppercase tracking-widest font-semibold
                    bg-transparent text-text-strong border border-border-soft
                    hover:border-border/80 hover:text-text
                    transition-colors
                    focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-text-mid"
                aria-label="Analysis for {{ $name }}"
            >
                <span aria-hidden="true">&#9432;</span>
                <span>Analysis</span>
            </button>
        </div>
    </div>
</article>
