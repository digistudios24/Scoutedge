@props([
    'item'        => [],   // NflTodaySlateService player row + Agent 1 tdScore
    'game'        => [],   // enclosing NFL game context (home_team, away_team, ...)
    'itemIndex'   => 0,    // stable index used to key the ANALYSIS drawer
    'sport'       => 'NFL',// sport code, needed to key the watchlist set
    'watchedKeys' => [],   // array<"SPORT|player_name"> of today's starred picks
    'gameIndex'   => null, // optional, game index for toggleWatch
    'playerIndex' => null, // optional, post-filter player index within the game
])

@php
    use App\Support\NflAssets;

    $name     = (string) ($item['name'] ?? 'Unknown');
    $team     = (string) ($item['team'] ?? '');
    $position = $item['position'] ?? null;
    $espnId   = $item['espn_id'] ?? null;
    $isHome   = (bool) ($item['is_home'] ?? false);

    // Opponent, from the player row when present, otherwise derive from the
    // enclosing game payload so a slate service that omits `opponent` still
    // renders correctly.
    $opponent = $item['opponent']
        ?? ($isHome ? ($game['away_team'] ?? null) : ($game['home_team'] ?? null));

    $headshot = NflAssets::headshot(is_numeric($espnId) ? (int) $espnId : null);
    $initials = NflAssets::initials($name);

    // Agent 1's TdScore payload, same shape rules as HrScore. Every field
    // is optional so the card degrades gracefully when a row hasn't been
    // scored yet.
    $td          = is_array($item['tdScore'] ?? null) ? $item['tdScore'] : [];
    $score       = $td['score']           ?? null;
    $tier        = $td['tier']            ?? null;
    $medal       = $td['medal']           ?? null;
    $recentTd    = $td['recentTd']        ?? null;
    $oppDefRank  = $td['opponentDefRank'] ?? null;
    $defenseTag  = (string) ($td['defenseTag'] ?? 'NEUTRAL');

    // Tier ring: elite = green glow, target = amber, watch = dim, avoid = red.
    $tierRing = match($tier) {
        'elite'  => 'ring-2 ring-green/50',
        'target' => 'ring-2 ring-amber/40',
        'avoid'  => 'ring-2 ring-red/40',
        default  => 'ring-1 ring-border-soft',
    };

    // Score tint mirrors the tier / raw score bucket.
    $scoreTone = match(true) {
        $tier === 'elite',  is_numeric($score) && $score >= 80 => 'text-green',
        $tier === 'target', is_numeric($score) && $score >= 60 => 'text-amber',
        $tier === 'avoid',  is_numeric($score) && $score < 40  => 'text-red',
        default => 'text-text',
    };

    // Defense-tag pill subtitle, "#9 vs RB". Skip the "vs POS" leg when we
    // don't know the position so we never render an empty "vs".
    $rankLabel = is_numeric($oppDefRank) ? '#' . (int) $oppDefRank : null;
    $tagSubtitle = null;
    if ($rankLabel !== null && $position) {
        $tagSubtitle = "{$rankLabel} vs {$position}";
    } elseif ($rankLabel !== null) {
        $tagSubtitle = $rankLabel;
    } elseif ($position) {
        $tagSubtitle = "vs {$position}";
    }

    // Vegas team-implied POINT total + heat tier. Tier thresholds scale to
    // NFL: hot ≥ 27.5, warm 22-27.5, cool < 22. Null → chip is hidden.
    $teamImplied = $item['team_implied'] ?? null;
    $impliedTier = $item['team_implied_tier'] ?? 'unknown';
    $impliedChip = match($impliedTier) {
        'hot'  => 'bg-green/15 text-green border-green/30',
        'warm' => 'bg-amber/15 text-amber border-amber/30',
        'cool' => 'bg-slate-mid/50 text-text-dim border-border-soft',
        default => null,
    };

    // Rank chip (podium context), set by Today::topPicks; null when the
    // card is rendered inside a game group (that stack doesn't rank
    // across games).
    $rank = $item['_rank'] ?? null;

    // --- Situational badges, the "DUE" and "CHEAT CODE" system ---
    //
    // DUE = solid red-zone opportunity that hasn't converted into elite-
    // tier scoring. The market has probably priced this player near
    // baseline; if usage is real the TD equity is still there. Proxy:
    //   red-zone touches per game >= 2.5 AND score is target/watch
    //   (40-69). Elite already reflects the opportunity in the score;
    //   avoid indicates something else is off. Middle band = due.
    $rzTouches = is_array($item['redzone'] ?? null)
        ? ($item['redzone']['touches_per_game'] ?? null)
        : null;
    // Play-by-play red-zone band (elite / strong for the position) when
    // present; the box-score proxy keeps the old touches threshold.
    $rzIsPbp = ($item['redzone']['source'] ?? null) === 'pbp';
    $rzBand = $item['redzone']['band'] ?? null;
    $rzStrong = $rzIsPbp ? $rzBand !== null : (is_numeric($rzTouches) && (float) $rzTouches >= 2.5);
    $rzElite = $rzIsPbp ? $rzBand === 'elite' : (is_numeric($rzTouches) && (float) $rzTouches >= 3.0);
    $isDue = $rzStrong
        && is_numeric($score)
        && $score >= 40
        && $score < 70;

    // CHEAT CODE = stacked signal. +1 when the pick is elite AND on a
    // Vegas-hot team (both signals fire together). +2 layers red-zone
    // volume on top so a goal-line back in a shootout gets the marquee
    // "you're missing free money" indicator. Below elite we don't stamp
    // a cheat code, the whole point is that all three of tier / vegas
    // / role align.
    $cheatCode = null;
    if ($tier === 'elite' && $impliedTier === 'hot') {
        $cheatCode = 1;
        if ($rzElite) {
            $cheatCode = 2;
        }
    }
@endphp

<article
    class="relative rounded-r14 bg-slate/60 border border-border-soft {{ $tierRing }}
           p-4 transition-colors focus-within:border-green/40 hover:border-border/80"
    aria-label="{{ $name }} anytime touchdown pick"
>
    {{-- Row 1: rank | headshot | identity | medal ------------------------- --}}
    <div class="flex items-start gap-3">

        {{-- Big rank digit (podium context only). Anchors the row and reads
             at a glance like a leaderboard rather than a table. Skipped in
             game-grouped rendering where cards aren't cross-game ranked. --}}
        @if(is_numeric($rank))
            <div class="shrink-0 w-10 text-center pt-1" aria-hidden="true">
                <div class="font-mono text-[26px] leading-none font-semibold
                            {{ $rank <= 3 ? 'text-green' : 'text-text-mid' }}
                            tabular-nums">{{ (int) $rank }}</div>
            </div>
        @endif

        {{-- Player headshot (or initials fallback). Lazy-loaded so a full
             NFL Sunday slate doesn't fire hundreds of CDN requests up-front. --}}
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
                            <span class="font-mono">{{ $team }}</span>@if($position) · {{ $position }}@endif
                        </span>

                        {{-- Injury designation pill, only Questionable renders here.
                             Doubtful / Out / IR / PUP are dropped by the slate filter
                             before reaching this component. Q gets an amber warning
                             + 0.75x score haircut applied upstream in the service. --}}
                        @php
                            $injuryDesignation = $item['injury']['designation'] ?? null;
                            $injuryImpact      = $item['injury']['impact'] ?? null;
                        @endphp
                        @if($injuryDesignation === 'Questionable')
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-amber/15 text-amber border border-amber/40"
                                aria-label="Injury designation: Questionable{{ $injuryImpact ? ', '.$injuryImpact : '' }}"
                                title="{{ $injuryImpact ?: 'Listed as Questionable this week' }}"
                            >
                                <span aria-hidden="true">Q</span>
                                <span>Limited</span>
                            </span>
                        @elseif(! empty($item['active_confirmed']))
                            {{-- Sunday inactives posted (~90 min before kickoff)
                                 AND this player isn't on the list, confirmed to
                                 play. Same lock-badge language as MLB confirmed
                                 lineup. --}}
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-green/15 text-green border border-green/30"
                                aria-label="Confirmed active for this game"
                                title="Confirmed active, not on this week's inactives list"
                            >
                                <span aria-hidden="true">&#128274;</span>
                                <span>Active</span>
                            </span>
                        @endif

                        {{-- Vegas implied point total chip. Same EV mechanic
                             as MLB, an anytime-TD prop on a team implied for
                             30+ points is very different from one on a team
                             implied for 17. Hidden when the book hasn't
                             posted a line for this game. --}}
                        @if(is_numeric($teamImplied) && $impliedChip !== null)
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       border {{ $impliedChip }}"
                                aria-label="Team implied point total {{ number_format((float) $teamImplied, 1) }}"
                                title="Vegas implied points, {{ strtoupper($impliedTier) }} spot"
                            >
                                <span aria-hidden="true">&#x25B2;</span>
                                <span>{{ number_format((float) $teamImplied, 1) }} imp</span>
                            </span>
                        @endif

                        {{-- DUE badge, high red-zone usage that hasn't yet
                             cashed the score into the elite tier. Reads as
                             "market may be undervaluing." --}}
                        @if($isDue)
                            <span
                                class="inline-flex items-center gap-1 px-1.5 py-0.5 rounded-r7
                                       text-nano font-semibold uppercase tracking-widest
                                       bg-amber/15 text-amber border border-amber/40"
                                aria-label="High red-zone opportunity, score not yet elite"
                                title="Strong red-zone role for the position with a target/watch score, opportunity ahead of production"
                            >
                                DUE
                            </span>
                        @endif

                        {{-- CHEAT CODE, stacked elite signal. +1 = elite +
                             hot Vegas; +2 layers red-zone volume too. Only
                             fires when everything is aligned. --}}
                        @if($cheatCode !== null)
                            <span
                                class="inline-flex items-center gap-1 px-2 py-0.5 rounded-r7
                                       text-nano font-bold uppercase tracking-widest
                                       bg-green/20 text-green border border-green/50
                                       shadow-[0_0_12px_-6px_rgba(0,255,135,0.6)]"
                                aria-label="Cheat code stack, level {{ $cheatCode }}"
                                title="Elite tier + hot Vegas total{{ $cheatCode >= 2 ? ' + red-zone volume' : '' }}"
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

            {{-- vs Opposing Defense line --}}
            @if($opponent)
                <div class="mt-2 flex items-center gap-2">
                    <span class="text-nano uppercase tracking-widest text-text-dim">vs</span>
                    <span class="text-meta text-text-strong truncate">
                        <span class="font-mono">{{ $opponent }}</span> Defense
                    </span>
                </div>
            @endif

            {{-- Defense tag pill (ATTACK / TARGET / NEUTRAL / AVOID) --}}
            <div class="mt-2">
                <x-pitcher-tag :type="$defenseTag" :subtitle="$tagSubtitle" />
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
        if ($recentTd !== null) {
            $tiles[] = [
                'label' => 'Recent',
                'value' => (string) (int) $recentTd . ' TD',
                'sub'   => 'L3',
                'tone'  => 'text-text',
            ];
        }
        if ($oppDefRank !== null) {
            $tiles[] = [
                'label' => 'Opp D',
                'value' => '#' . (int) $oppDefRank,
                'sub'   => $position ? 'vs ' . $position : null,
                'tone'  => 'text-text',
            ];
        }
    @endphp

    @if($tiles !== [])
        <div class="mt-3 grid gap-2" style="grid-template-columns: repeat({{ count($tiles) }}, minmax(0, 1fr));">
            @foreach($tiles as $tile)
                <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                    <div class="text-nano uppercase tracking-widest text-text-dim">{{ $tile['label'] }}</div>
                    <div class="mt-1 font-mono text-mono-lg {{ $tile['tone'] }} leading-none">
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

    {{-- Fair-odds strip. Same mechanic as the MLB card, model probability
         + fair odds so the anytime-TD score reads as a concrete
         "shop for anything better than -140" instruction. --}}
    @if(! empty($item['insight']))
        <x-pick-insight :insight="$item['insight']" sport="NFL" />
    @elseif(is_numeric($score))
        @php
            $modelProb = \App\Support\MoneylineMath::nflTdProbability((int) $score);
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

    {{-- Historical Hit-Rate badge, see hr-pick-card for the full
         rationale. Fixed-threshold color so the eye lands on winners. --}}
    @if (! empty($item['historical_rate']))
        @php
            $hr      = $item['historical_rate'];
            $rate    = (float) $hr['rate'];
            $samples = (int) $hr['samples'];
            $hits    = (int) $hr['hits'];
            $histTone = $rate >= 0.40 ? 'text-green'
                : ($rate >= 0.25 ? 'text-amber' : 'text-text-dim');
        @endphp
        <div class="mt-2 px-1 text-nano text-text-mid tracking-wide"
             aria-label="Historical hit rate for picks like this">
            <span class="font-mono {{ $histTone }}">{{ number_format($rate * 100, 0) }}% hit</span>
            <span class="text-text-dim">&middot; {{ $hits }}/{{ $samples }} &middot; last 60d &middot; picks like this</span>
        </div>
    @endif

    {{-- The Read, two-line templated commentary. Only populated on
         the top-5 picks per sport; silently absent elsewhere. --}}
    @if (! empty($item['read']))
        <div class="mt-2 flex flex-col gap-1 text-nano text-text-mid italic px-1" aria-label="Daily read">
            <div>{{ $item['read']['volume_line'] }}</div>
            <div>{{ $item['read']['context_line'] }}</div>
        </div>
    @endif

    {{-- Row 3: action buttons ------------------------------------------- --}}
    <div class="mt-4 flex items-center justify-between gap-2">
        <button
            type="button"
            wire:click="flagPlayer(
                @js($name),
                @js($team),
                @js(null),
                @js('NFL'),
                @js($position),
                @js(is_numeric($espnId) ? (int) $espnId : null)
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
            {{-- Watchlist star, see hr-pick-card for the full rationale. --}}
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
