@php
    $slate     = $this->slate;
    $dateLabel = $this->dateLabel;
    $gameCount = count($slate);
    $sport     = strtoupper((string) $this->sport);
    $isNfl     = $sport === 'NFL';

    // Cross-sport labels for the leaderboard section.
    $topPicksSubtitle = $isNfl ? 'Most likely to score a TD'   : 'Most likely to home run';
    $topPicksRankedBy = $isNfl ? 'Ranked by TD Score'          : 'Ranked by HR Score';
    $emptyBodyLabel   = $isNfl ? 'No games on the NFL slate.'  : 'No games on the slate.';
    $emptyHintLabel   = $isNfl ? 'Check back on game day.'     : 'Check back tomorrow.';

    // Flat index for the ANALYSIS drawer hook — a stable, session-scoped id
    // per pick (game × player position) that survives the sport toggle.
    $flatIndex = 0;

    // -----------------------------------------------------------------
    // KPI-strip inputs — computed by walking the slate once so we don't
    // hit any service twice. All null-safe (empty slate → "—" tiles).
    // -----------------------------------------------------------------
    $topScore      = null;
    $eliteCount    = 0;
    $attackCount   = 0;
    foreach ($slate as $game) {
        $players = is_array($game['players'] ?? null) ? $game['players'] : [];
        foreach ($players as $p) {
            if (! is_array($p)) continue;
            $hr = is_array($p['hrScore'] ?? null) ? $p['hrScore'] : (is_array($p['tdScore'] ?? null) ? $p['tdScore'] : []);
            $s  = $hr['score'] ?? null;
            if (is_numeric($s) && ($topScore === null || $s > $topScore)) { $topScore = (int) $s; }
            if (($hr['tier'] ?? null) === 'elite')            { $eliteCount++; }
            if (($hr['pitcherTag'] ?? null) === 'ATTACK')     { $attackCount++; }
        }
    }

    $kpiTiles = [
        ['label' => 'Games',           'value' => $gameCount > 0 ? str_pad((string) $gameCount, 2, '0', STR_PAD_LEFT) : '—', 'tone' => 'neutral', 'delta' => $isNfl ? 'NFL slate' : 'MLB slate'],
        ['label' => 'Top Pick Score',  'value' => $topScore,                    'tone' => 'green',   'delta' => $topScore !== null ? 'Highest on the board' : 'No picks scored yet'],
        ['label' => 'Elite Picks',     'value' => $eliteCount > 0 ? str_pad((string) $eliteCount, 2, '0', STR_PAD_LEFT) : '—', 'tone' => $eliteCount > 0 ? 'green' : 'neutral', 'delta' => 'Tier: elite'],
        ['label' => 'Attack Matchups', 'value' => $attackCount > 0 ? str_pad((string) $attackCount, 2, '0', STR_PAD_LEFT) : '—', 'tone' => $attackCount > 0 ? 'amber' : 'neutral', 'delta' => 'Pitcher: ATTACK'],
    ];

    $mobileTitle = $gameCount === 0
        ? 'Slate empty'
        : $gameCount.' '.\Illuminate\Support\Str::plural('game', $gameCount).' · '.$dateLabel;
    $desktopSub  = strtoupper($dateLabel).' · '.$gameCount.' '.\Illuminate\Support\Str::plural('game', $gameCount);
@endphp

<div>
<x-desktop-header
    eyebrow="Today's slate"
    :title="$mobileTitle"
    :desktop-title="'Tonight\'s'"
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
         Loading spinner — only shown for genuinely slow loads (>=750ms) via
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
                    First NFL load of the day can take up to a minute — we're pulling every team roster + recent-form + defense stats from ESPN. Won't take this long next time.
                </p>
            @endif
        </div>
    </div>

    <div wire:loading.delay.long.remove class="space-y-5">

        {{-- Sticky filter bar (sport tabs + min-score slider + sort). --}}
        <div class="px-6">
            <x-slate-filter-bar
                :sport="$sport"
                :game-count="$gameCount"
                :min-score="$minScore"
                :sort-by="$sortBy"
            />
        </div>

        {{-- =================================================================
             Empty state — no games at all (schedule empty or all-cut).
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

        {{-- =================================================================
             TONIGHT'S TOP FLAGS — cross-game leaderboard.
             Top 10 picks across the entire slate, sorted by HR Score.
             Each card carries the flat-index for the drawer, so tapping
             ANALYSIS here opens the same drawer as the game-view twin.
             ================================================================= --}}
        @php $topPicks = $this->topPicks; @endphp
        @if (! empty($topPicks))
            <section class="px-6 space-y-3">
                <div class="flex items-baseline justify-between">
                    <div>
                        <x-eyebrow color="green">Tonight's Top Flags</x-eyebrow>
                        <div class="text-card text-text mt-1">{{ $topPicksSubtitle }}</div>
                    </div>
                    <div class="text-nano uppercase text-text-dim tracking-widest">
                        {{ $topPicksRankedBy }}
                    </div>
                </div>

                <div class="space-y-3">
                    @foreach ($topPicks as $topPick)
                        @php
                            $rank      = $topPick['_rank'] ?? null;
                            $flatIdx   = $topPick['_flatIndex'] ?? 0;
                            $topGame   = $topPick['_game'] ?? [];
                            $topKey    = 'top-'.$sport.'-'.$flatIdx.'-'.($topPick['name'] ?? '');
                            $medalType = $topPick['hrScore']['medal']
                                       ?? $topPick['tdScore']['medal']
                                       ?? null;
                            $isTopThree = in_array($medalType, ['gold', 'silver', 'bronze'], true);

                            // Per-tier visual language for the rank rail.
                            // Use HEX arbitrary values for silver/bronze — the app's
                            // custom `slate` token collides with Tailwind's default
                            // `slate-*` scale (making from-slate-200 fall back to
                            // black-on-black). Hex is bulletproof.
                            //
                            // No box-shadow glow: with bg-clip-text the shadow lands
                            // on the element's full rectangle, drawing a visible
                            // "box" behind the number. The gradient text alone is
                            // enough — the medal reads through the gradient itself.
                            [$rankGradient, $rankLabel, $accentBar] = match ($medalType) {
                                'gold'   => ['from-[#FDE047] via-[#FACC15] to-[#F59E0B]', 'Top Pick', 'bg-gradient-to-b from-[#FACC15] to-[#F59E0B]'],
                                'silver' => ['from-[#E5E7EB] via-[#CBD5E1] to-[#94A3B8]', 'Silver',   'bg-gradient-to-b from-[#CBD5E1] to-[#94A3B8]'],
                                'bronze' => ['from-[#F59E0B] via-[#D97706] to-[#92400E]', 'Bronze',   'bg-gradient-to-b from-[#D97706] to-[#B45309]'],
                                default  => ['from-green via-green to-green/70',           'On Watch', 'bg-green/60'],
                            };
                        @endphp

                        {{-- Leaderboard row = rank RAIL (left) + hr-pick-card (right).
                             The rail is a dedicated column with a giant gradient rank
                             number and a tier label. Top 3 get a real glow + gradient
                             ribbon; 4-10 get the green ScoutEdge accent so they still
                             read as "ranked" without hijacking the podium colors. --}}
                        <div wire:key="{{ $topKey }}" class="flex items-stretch gap-3 group">

                            {{-- RANK RAIL --}}
                            <div class="relative flex-shrink-0 w-16 sm:w-20 flex flex-col items-center justify-center py-3">
                                {{-- Big gradient rank number --}}
                                <div class="text-mono font-bold leading-none tracking-tighter
                                            text-[2.75rem] sm:text-[3.25rem]
                                            text-transparent bg-clip-text bg-gradient-to-b {{ $rankGradient }}
                                            transition-transform group-hover:scale-105"
                                     aria-hidden="true">
                                    {{ str_pad((string) $rank, 2, '0', STR_PAD_LEFT) }}
                                </div>

                                {{-- Tier label under the number --}}
                                <div @class([
                                    'text-nano uppercase tracking-widest mt-1',
                                    'text-[#FACC15]'          => $medalType === 'gold',
                                    'text-[#CBD5E1]'          => $medalType === 'silver',
                                    'text-[#D97706]'          => $medalType === 'bronze',
                                    'text-text-dim'           => ! $isTopThree,
                                ])>
                                    {{ $rankLabel }}
                                </div>

                                {{-- Vertical accent line on the right edge of the rail
                                     — subtle for 4-10, gradient for the podium. --}}
                                <div class="absolute top-2 bottom-2 right-0 w-[3px] rounded-full {{ $accentBar }} opacity-70"></div>

                                {{-- Screen-reader-only rank announcement --}}
                                <span class="sr-only">Rank {{ $rank }}{{ $isTopThree ? ', '.$rankLabel : '' }}</span>
                            </div>

                            {{-- PICK CARD — route to the sport-matched variant. --}}
                            <div class="flex-1 min-w-0">
                                @if($isNfl)
                                    <x-td-pick-card
                                        :item="$topPick"
                                        :game="$topGame"
                                        :item-index="$flatIdx"
                                    />
                                @else
                                    <x-hr-pick-card
                                        :item="$topPick"
                                        :game="$topGame"
                                        :item-index="$flatIdx"
                                    />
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
            </section>
        @endif

        {{-- =================================================================
             Game-grouped list — one section per game.
             Each game renders <x-game-header-card /> then a stack of
             <x-hr-pick-card /> for its filtered/sorted picks.
             ================================================================= --}}
        <div class="space-y-6 px-6">
            @foreach ($slate as $game)
                @php
                    $players = $game['players'] ?? [];
                    $gameKey = 'game-'.$sport.'-'.($game['game_id'] ?? $loop->index);
                @endphp

                <section wire:key="{{ $gameKey }}" class="rounded-r14 border border-border-soft bg-slate/30 overflow-hidden">

                    @if($isNfl)
                        <x-nfl-game-header-card :game="$game" />
                    @else
                        <x-game-header-card :game="$game" />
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
                                @php $playerKey = 'pick-'.$sport.'-'.$flatIndex.'-'.($player['name'] ?? ''); @endphp
                                <div wire:key="{{ $playerKey }}">
                                    @if($isNfl)
                                        <x-td-pick-card
                                            :item="$player"
                                            :game="$game"
                                            :item-index="$flatIndex"
                                        />
                                    @else
                                        <x-hr-pick-card
                                            :item="$player"
                                            :game="$game"
                                            :item-index="$flatIndex"
                                        />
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
         Analysis drawer — slide-in receipts for the pick currently under
         analyze(). Rendered only when the Livewire component has an open
         pick; the drawer itself owns close-on-ESC / close-on-backdrop.
         ===================================================================== --}}
    @if ($this->analyzingItem)
        <x-pick-analysis-drawer :item="$this->analyzingItem" />
    @endif
</div>
</div>
