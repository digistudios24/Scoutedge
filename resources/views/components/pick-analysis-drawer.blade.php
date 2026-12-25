@props([
    'item' => [],   // one pick from Today::analyzingItem(), see docblock there.
])

@php
    // ---------------------------------------------------------------------
    // Sport routing. The presence of `tdScore` on the item is the sole
    // signal, NflTodaySlateService attaches it, TodaySlateService doesn't.
    // If both are somehow present (defensive), prefer the one matching
    // the current Livewire sport prop when it's readable, else prefer
    // tdScore (the newer surface).
    // ---------------------------------------------------------------------
    $hasTd   = is_array($item['tdScore'] ?? null);
    $hasHr   = is_array($item['hrScore'] ?? null);
    $hasGoal = is_array($item['goalScore'] ?? null);
    $hasNba  = is_array($item['nbaScore'] ?? null);
    $isNhl   = $hasGoal && ! $hasTd && ! $hasHr && ! $hasNba;
    $isNba   = $hasNba && ! $hasTd && ! $hasHr && ! $hasGoal;
    $isNfl   = $hasTd && ! $hasHr && ! $hasGoal && ! $hasNba;
    if ($hasTd && $hasHr) {
        // Both present, resolve by pick position (NFL rows never have
        // mlb_id, MLB rows always do).
        $isNfl = ! isset($item['mlb_id']);
    }

    // ---------------------------------------------------------------------
    // Normalise every field. The pick payload originates from the slate
    // service and rides through a Livewire computed, so shapes are
    // dependable, but every read is guarded so a partial payload renders
    // instead of exploding.
    // ---------------------------------------------------------------------
    $name     = (string) ($item['name'] ?? 'Unknown');
    $team     = (string) ($item['team'] ?? '');
    $position = $item['position'] ?? null;
    $mlbId    = $item['mlb_id'] ?? null;
    $mlbIdInt = is_numeric($mlbId) ? (int) $mlbId : null;
    $espnId   = $item['espn_id'] ?? null;
    $espnIdInt = is_numeric($espnId) ? (int) $espnId : null;

    $nhlId    = $item['nhl_id'] ?? null;
    $nhlIdInt = is_numeric($nhlId) ? (int) $nhlId : null;

    $nbaId    = $item['nba_id'] ?? null;
    $nbaIdInt = is_numeric($nbaId) ? (int) $nbaId : null;

    if ($isNba) {
        $headshot = (string) ($item['headshot'] ?? '');
        if ($headshot === '' && $nbaIdInt !== null) {
            $headshot = 'https://a.espncdn.com/i/headshots/nba/players/full/'.$nbaIdInt.'.png';
        }
        $initials = strtoupper(mb_substr($name, 0, 1));
    } elseif ($isNhl) {
        // NHL headshot, slate service sets 'headshot'; fall back to the
        // NHL assets CDN mug URL when absent.
        $headshot = (string) ($item['headshot'] ?? '');
        if ($headshot === '' && $nhlIdInt !== null) {
            $headshot = 'https://assets.nhle.com/mugs/nhl/latest/'.$nhlIdInt.'.png';
        }
        $initials = strtoupper(mb_substr($name, 0, 1));
    } elseif ($isNfl) {
        $headshot = \App\Support\NflAssets::headshot($espnIdInt);
        $initials = \App\Support\NflAssets::initials($name);
    } else {
        $headshot = \App\Support\MlbAssets::headshot($mlbIdInt);
        $initials = \App\Support\MlbAssets::initials($name);
    }

    // Sport-agnostic score DTO used for tier / medal / breakdown / score.
    $hr        = is_array($item['hrScore'] ?? null) ? $item['hrScore'] : [];
    $td        = is_array($item['tdScore'] ?? null) ? $item['tdScore'] : [];
    $goal      = is_array($item['goalScore'] ?? null) ? $item['goalScore'] : [];
    $nba       = is_array($item['nbaScore'] ?? null) ? $item['nbaScore'] : [];
    $scoreDto  = $isNba ? $nba : ($isNhl ? $goal : ($isNfl ? $td : $hr));

    $score     = $scoreDto['score']     ?? null;
    $tier      = $scoreDto['tier']      ?? null;
    $medal     = $scoreDto['medal']     ?? null;
    $breakdown = is_array($scoreDto['breakdown'] ?? null) ? $scoreDto['breakdown'] : [];

    // MLB-only fields, safely null when isNfl.
    $recentHr   = $hr['recentHr']   ?? null;
    $splitOps   = $hr['splitOps']   ?? null;
    $pitcherTag = $hr['pitcherTag'] ?? 'NEUTRAL';

    // NFL-only fields, safely null when ! isNfl.
    $recentTd     = $td['recentTd']        ?? null;
    $oppDefRank   = $td['opponentDefRank'] ?? null;
    $defenseTag   = (string) ($td['defenseTag'] ?? 'NEUTRAL');

    // NFL red-zone usage, see NflRedZoneProfile. Each field is nullable
    // (rec-only skill player has no carry share; a rookie with <2 games
    // returns the whole block as nulls). The section only renders when
    // touches_per_game > 0, so a data-gap player looks the same as before.
    $rzTouches  = is_array($item['redzone'] ?? null) ? ($item['redzone']['touches_per_game'] ?? null) : null;
    $rzTargets  = is_array($item['redzone'] ?? null) ? ($item['redzone']['target_share']     ?? null) : null;
    $rzCarries  = is_array($item['redzone'] ?? null) ? ($item['redzone']['carry_share']      ?? null) : null;
    $rzXtd      = is_array($item['redzone'] ?? null) ? ($item['redzone']['xtd_per_game']     ?? null) : null;
    $rzXtdShare = is_array($item['redzone'] ?? null) ? ($item['redzone']['xtd_share']        ?? null) : null;
    $rzInside10 = is_array($item['redzone'] ?? null) ? ($item['redzone']['inside10_per_game'] ?? null) : null;

    // Fallback: derive a rough score from probability when Agent 1 hasn't
    // populated hrScore for this row yet.
    if ($score === null && isset($item['probability_score']) && is_numeric($item['probability_score'])) {
        $score = (int) round(((float) $item['probability_score']) * 100);
    }

    $batter        = is_array($item['batter'] ?? null) ? $item['batter'] : null;
    $batterHand    = $batter['bats'] ?? null;
    $handEdge      = $batter['handedness_edge'] ?? null;
    $topModifiers  = is_array($item['top_modifiers'] ?? null) ? $item['top_modifiers'] : [];

    $tierLabel = $tier ? strtoupper((string) $tier) : null;
    $medalGlyph = match($medal) {
        'gold'   => '1st',
        'silver' => '2nd',
        'bronze' => '3rd',
        default  => null,
    };

    // ----- Enclosing game context ---------------------------------------
    $game = is_array($item['_game'] ?? null) ? $item['_game'] : [];
    $homeTeam       = (string) ($game['home_team'] ?? '');
    $awayTeam       = (string) ($game['away_team'] ?? '');

    // Which pitcher does THIS batter face? Home hitters face the AWAY
    // starter; away hitters face the HOME starter. Read the right side of
    // the game payload based on batter's team.
    $batterTeamUpper = strtoupper((string) ($item['team'] ?? ''));
    $batterIsHome    = $homeTeam !== '' && $batterTeamUpper === strtoupper($homeTeam);

    if ($batterIsHome) {
        $oppPitcher     = $game['starter_away'] ?? null;
        $oppPitcherHand = $game['starter_away_hand'] ?? null;
        $oppPitcherId   = $game['starter_away_mlb_id'] ?? null;
        $oppPitcherHr9  = $game['starter_away_hr9'] ?? null;
        $arsenalKey     = 'starter_away_arsenal';
    } else {
        $oppPitcher     = $game['starter_home'] ?? null;
        $oppPitcherHand = $game['starter_home_hand'] ?? null;
        $oppPitcherId   = $game['starter_home_mlb_id'] ?? null;
        $oppPitcherHr9  = $game['starter_home_hr9'] ?? null;
        $arsenalKey     = 'starter_home_arsenal';
    }

    // Weather + park, TodaySlateService doesn't currently ship these on
    // the game payload, but we read them defensively so a follow-up that
    // adds them lights up the drawer without another edit here. The NFL
    // service ships a plain-text `weather_summary` string instead.
    $weather   = is_array($game['weather'] ?? null) ? $game['weather'] : null;
    $weatherNflSummary = is_string($game['weather_summary'] ?? null) ? $game['weather_summary'] : null;

    $parkIndex = (! $isNfl && ! $isNhl && ! $isNba && $homeTeam !== '')
        ? \App\Data\MlbStadiums::parkHrIndex($homeTeam)
        : null;
    $stadium   = (! $isNfl && ! $isNhl && ! $isNba && $homeTeam !== '')
        ? \App\Data\MlbStadiums::findByTeamCode($homeTeam)
        : null;
    $parkName  = is_array($stadium) ? ($stadium['name'] ?? null) : null;

    // Arsenal, attached by TodaySlateService::buildSlate. MLB-only. Read
    // the correct starter's arsenal based on the batter's side of the game.
    $arsenal = is_array($game[$arsenalKey] ?? null) ? $game[$arsenalKey] : null;
    $arsenalPitches = is_array($arsenal['pitches'] ?? null) ? $arsenal['pitches'] : [];

    // NFL-only enclosing context.
    $nflIsHome    = (bool) ($item['is_home'] ?? false);
    $nflOpponent  = $item['opponent']
                    ?? ($nflIsHome ? ($game['away_team'] ?? null) : ($game['home_team'] ?? null));
    $nflVenue     = $game['venue'] ?? null;
    $nflScript    = $game['game_script_hint'] ?? null;

    // ----- Pill styling helpers -----------------------------------------
    $tierRingClass = match($tier) {
        'elite'  => 'ring-2 ring-green/60',
        'target' => 'ring-2 ring-amber/50',
        'avoid'  => 'ring-2 ring-red/50',
        default  => 'ring-1 ring-border-soft',
    };
    $scoreTone = match($tier) {
        'elite'  => 'text-green',
        'target' => 'text-amber',
        'avoid'  => 'text-red',
        default  => 'text-text',
    };
    // The matchup pill = pitcher tag for MLB, defense tag for NFL.
    $matchupTag = $isNfl ? $defenseTag : $pitcherTag;
    $pitcherTagClasses = match($matchupTag) {
        'ATTACK' => 'bg-green/15 text-green border-green/40',
        'TARGET' => 'bg-amber/15 text-amber border-amber/40',
        'AVOID'  => 'bg-red/15 text-red border-red/40',
        default  => 'bg-slate-mid/60 text-text-mid border-border-soft',
    };
    $medalBadge = match($medal) {
        'gold'   => 'bg-amber/15 text-amber border-amber/40',
        'silver' => 'bg-text-mid/10 text-text-strong border-border-soft',
        'bronze' => 'bg-red/10 text-red border-red/30',
        default  => null,
    };

    // ----- Flag prefill link (same shape as the small +FLAG button) -----
    $flagQuery = [
        'player' => $name,
        'team'   => $team,
    ];
    if ($isNfl) {
        $flagQuery['sport'] = 'NFL';
        if ($position) {
            $flagQuery['position'] = $position;
        }
        if ($espnIdInt !== null && $espnIdInt > 0) {
            $flagQuery['espn_id'] = $espnIdInt;
        }
    } elseif ($isNhl) {
        $flagQuery['sport'] = 'NHL';
        if ($position) {
            $flagQuery['position'] = $position;
        }
        if ($nhlIdInt !== null && $nhlIdInt > 0) {
            $flagQuery['nhl_id'] = $nhlIdInt;
        }
    } elseif ($isNba) {
        $flagQuery['sport'] = 'NBA';
        if ($position) {
            $flagQuery['position'] = $position;
        }
        if ($nbaIdInt !== null && $nbaIdInt > 0) {
            $flagQuery['nba_id'] = $nbaIdInt;
        }
    } else {
        if ($mlbIdInt !== null && $mlbIdInt > 0) {
            $flagQuery['mlb_id'] = $mlbIdInt;
        }
        if (is_numeric($oppPitcherId) && (int) $oppPitcherId > 0) {
            $flagQuery['pitcher_mlb_id'] = (int) $oppPitcherId;
        }
    }
    $flagHref = route('flags.new', $flagQuery, absolute: false);

    // Number formatting helpers.
    $fmtDelta = function ($delta): string {
        if (! is_numeric($delta)) return '-';
        $v = (float) $delta;
        $sign = $v > 0 ? '+' : ($v < 0 ? '' : '');
        return $sign . (abs($v - (int) $v) < 0.05
            ? (string) (int) round($v)
            : number_format($v, 1));
    };
    $fmtRate = function ($v, int $decimals = 3): string {
        if ($v === null || $v === '' || ! is_numeric($v)) return '-';
        return number_format((float) $v, $decimals, '.', '');
    };
@endphp

{{-- =====================================================================
     Drawer overlay. Clicks on the backdrop (self, not children) close.
     ESC closes via the outer div's keydown handler. Focus is placed on
     the close button on mount for keyboard nav.
     ===================================================================== --}}
<div
    role="dialog"
    aria-modal="true"
    aria-labelledby="pick-analysis-title"
    wire:click.self="closeAnalysis"
    wire:keydown.escape.window="closeAnalysis"
    tabindex="-1"
    class="fixed inset-0 z-50 flex justify-center md:justify-end
           bg-black/60 backdrop-blur-sm
           animate-[fadeIn_120ms_ease-out]"
>
    <aside
        class="relative w-full md:max-w-md
               bg-canvas border-l border-border-soft
               md:rounded-l-r14 rounded-t-r14 md:rounded-t-none
               shadow-2xl
               max-h-full md:max-h-screen overflow-y-auto
               translate-y-0
               md:translate-x-0
               p-5 pt-4"
    >
        {{-- Close button ------------------------------------------------ --}}
        <div class="flex justify-end -mr-1 -mt-1 mb-1">
            <button
                type="button"
                wire:click="closeAnalysis"
                class="inline-flex items-center justify-center w-9 h-9 rounded-full
                       text-text-mid hover:text-text-strong hover:bg-slate/60
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green
                       transition-colors"
                aria-label="Close analysis"
                autofocus
            >
                <span aria-hidden="true" class="text-xl leading-none">&times;</span>
            </button>
        </div>

        {{-- Identity ---------------------------------------------------- --}}
        <div class="flex items-start gap-3 mb-4">
            <div class="shrink-0">
                @if($headshot)
                    <img
                        src="{{ $headshot }}"
                        alt="{{ $name }}"
                        width="80" height="80"
                        loading="lazy"
                        class="w-20 h-20 rounded-full bg-slate-mid object-cover border border-border-soft {{ $tierRingClass }}"
                    />
                @else
                    <div
                        class="w-20 h-20 rounded-full bg-slate-mid flex items-center justify-center
                               border border-border-soft {{ $tierRingClass }}"
                        aria-label="{{ $name }} initials"
                    >
                        <span class="font-mono text-mono-xl text-text-mid">{{ $initials }}</span>
                    </div>
                @endif
            </div>

            <div class="min-w-0 flex-1">
                <h2 id="pick-analysis-title" class="text-title text-text font-semibold tracking-tight truncate">
                    {{ strtoupper($name) }}
                </h2>
                <div class="mt-0.5 text-eyebrow uppercase text-text-mid tracking-widest">
                    {{ $team }}@if($position) · {{ $position }}@endif@if(! $isNfl && ! $isNhl && ! $isNba && $batterHand) · {{ $batterHand }}HB @endif
                </div>
                @if($medalGlyph && $medalBadge)
                    <span class="mt-2 inline-flex items-center px-2 py-0.5 rounded-r7
                                 text-nano uppercase tracking-widest font-semibold border {{ $medalBadge }}">
                        {{ $medalGlyph }} on slate
                    </span>
                @endif
            </div>
        </div>

        {{-- Score banner ------------------------------------------------ --}}
        @if(is_numeric($score))
            <div class="rounded-r12 border border-border-soft bg-slate/50 px-4 py-3 mb-4 text-center">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest">SCORE</div>
                <div class="mt-1 flex items-baseline justify-center gap-2">
                    <span class="font-mono text-mono-xl {{ $scoreTone }} leading-none">{{ (int) $score }}</span>
                    @if($tierLabel)
                        <span class="text-eyebrow uppercase tracking-widest {{ $scoreTone }}">
                            · {{ $tierLabel }}
                        </span>
                    @endif
                </div>
            </div>
        @endif

        {{-- Matchup, NFL branch. Guarded by $isNfl so the MLB block below
             renders whenever the pick isn't NFL. Split into TWO independent
             top-level @if blocks (rather than @if/@else) because Livewire's
             BLOCK-marker wrapping around a nested @if/@else pair breaks the
             PHP `if/else` pairing at compile time. --}}
        @if($isNfl && ($nflOpponent || $nflVenue || $weatherNflSummary || ($matchupTag && $matchupTag !== 'NEUTRAL')))
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Matchup</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-2.5 space-y-1.5">
                    @if($nflOpponent)
                        <div class="text-card text-text truncate">
                            vs <span class="font-mono">{{ $nflOpponent }}</span> Defense
                            @if(is_numeric($oppDefRank))
                                <span class="text-text-mid">(#{{ (int) $oppDefRank }}@if($position) vs {{ $position }}@endif)</span>
                            @endif
                        </div>
                    @endif
                    @if($nflVenue)
                        <div class="text-meta text-text-mid">{{ $nflVenue }}</div>
                    @endif
                    @if($matchupTag && $matchupTag !== 'NEUTRAL')
                        <div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                text-nano uppercase tracking-widest font-semibold {{ $pitcherTagClasses }}">
                                {{ $matchupTag }}@if(is_numeric($oppDefRank)) · #{{ (int) $oppDefRank }}@if($position) vs {{ $position }}@endif @endif
                            </span>
                        </div>
                    @endif
                    @if(is_string($weatherNflSummary) && trim($weatherNflSummary) !== '')
                        <div class="text-meta text-text-mid font-mono">{{ $weatherNflSummary }}</div>
                    @endif
                    @if(is_string($nflScript) && strtoupper($nflScript) !== 'NEUTRAL' && trim($nflScript) !== '')
                        <div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                text-nano uppercase tracking-widest font-semibold
                                bg-slate-mid/70 text-text-mid border-border-soft">
                                Game script: {{ $nflScript }}
                            </span>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Opponent Defense · EPA, NFL. More analytically credible than
             the raw rank: EPA/play is the public-stat default for defense
             quality. Negative = good defense. Below the Matchup block,
             above Baseline Profile. Hidden entirely when the service
             returned no payload (null-safe guardrail per spec). --}}
        @php
            $defEpa = is_array($item['defense_epa'] ?? null) ? $item['defense_epa'] : null;
            $defEpaVal     = is_array($defEpa) ? ($defEpa['epa_per_play_vs_position'] ?? null) : null;
            $defEpaAvg     = is_array($defEpa) ? ($defEpa['epa_per_play_league_avg']  ?? null) : null;
            $defEpaRank    = is_array($defEpa) ? ($defEpa['league_rank']              ?? null) : null;
            $defEpaTag     = is_array($defEpa) ? (string) ($defEpa['difficulty_tag']  ?? '') : '';
            $defEpaSource  = is_array($defEpa) ? (string) ($defEpa['source_label']    ?? '') : '';
            $defEpaIsProxy = $defEpaSource !== '' && str_starts_with(strtolower($defEpaSource), 'proxy');

            // Signed EPA with 2dp, "+0.05" / "-0.08" / "0.00".
            $fmtEpa = function ($v): string {
                if (! is_numeric($v)) return '-';
                $n = (float) $v;
                $sign = $n > 0 ? '+' : ($n < 0 ? '-' : '');
                return $sign . number_format(abs($n), 2, '.', '');
            };

            $epaTagClasses = match($defEpaTag) {
                'EASY'   => 'bg-green/15 text-green border-green/40',
                'TOUGH'  => 'bg-amber/15 text-amber border-amber/40',
                'BRUTAL' => 'bg-red/15 text-red border-red/40',
                default  => 'bg-slate-mid/60 text-text-mid border-border-soft',
            };
            $epaVerdict = match($defEpaTag) {
                'EASY'   => 'Beatable spot, target the fade',
                'TOUGH'  => 'Capped upside',
                'BRUTAL' => 'Avoid unless you love the leverage',
                'NEUTRAL' => 'Middle of the pack',
                default   => null,
            };
            $epaValueTone = match($defEpaTag) {
                'EASY'   => 'text-green',
                'TOUGH'  => 'text-amber',
                'BRUTAL' => 'text-red',
                default  => 'text-text',
            };
        @endphp
        @if($isNfl && is_numeric($defEpaVal) && is_numeric($defEpaAvg) && is_numeric($defEpaRank))
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                    Opponent Defense · EPA
                    @if($defEpaIsProxy)
                        <span class="ml-1 text-text-dim normal-case tracking-normal"
                              title="ESPN's public feed doesn't ship per-position EPA/play; this is a position-weighted proxy derived from opponent yards-allowed per game.">
                            · proxy
                        </span>
                    @endif
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 text-center">
                    <div class="font-mono text-mono-xl {{ $epaValueTone }} leading-none">
                        {{ $fmtEpa($defEpaVal) }}
                    </div>
                    <div class="mt-1 text-meta text-text-mid">
                        League avg <span class="font-mono text-text">{{ $fmtEpa($defEpaAvg) }}</span>
                        · Rank <span class="font-mono text-text">#{{ (int) $defEpaRank }}/32</span>
                    </div>
                    @if($defEpaTag !== '')
                        <div class="mt-2">
                            <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                         text-nano uppercase tracking-widest font-semibold {{ $epaTagClasses }}">
                                {{ $defEpaTag }}
                            </span>
                        </div>
                    @endif
                    @if($epaVerdict !== null)
                        <div class="mt-2 text-meta text-text-strong">{{ $epaVerdict }}</div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Matchup, NHL branch. --}}
        @if($isNhl)
            @php
                $nhlIsHome = (bool) ($item['is_home'] ?? false);
                $oppGoalie = $nhlIsHome ? ($game['away_goalie'] ?? null) : ($game['home_goalie'] ?? null);
                $goalieTag = (string) ($goal['goalieTag'] ?? 'NEUTRAL');
                $goalieTagClasses = match($goalieTag) {
                    'ATTACK' => 'bg-green/15 text-green border-green/40',
                    'TARGET' => 'bg-amber/15 text-amber border-amber/40',
                    'AVOID'  => 'bg-red/15 text-red border-red/40',
                    default  => 'bg-slate-mid/60 text-text-mid border-border-soft',
                };
                $nhlOpponent = $nhlIsHome ? ($game['away_team'] ?? null) : ($game['home_team'] ?? null);
                $nhlVenue    = $game['venue'] ?? null;
                $ppRole      = $goal['ppRole'] ?? null;
                $shotsPg     = $goal['shotsPerGame'] ?? null;
                $recentG     = $goal['recentGoals'] ?? null;

                // xG, service surfaces three fields on the player row; only
                // render tiles when the sample is large enough to trust
                // (>= 5 games) and both rate fields present.
                $xgPerGame     = $item['xg_per_game']     ?? null;
                $xgPerShot     = $item['xg_per_shot']     ?? null;
                $xgSampleGames = $item['xg_sample_games'] ?? null;
                $showXg = is_numeric($xgSampleGames) && (int) $xgSampleGames >= 5
                       && (is_numeric($xgPerGame) || is_numeric($xgPerShot));

                // B2B, opposing goalie fatigue pill. Read the slate's
                // isBackToBack flag on the goalie block; null = unknown,
                // only render the pill on an unambiguous true.
                $goalieB2B = is_array($oppGoalie) ? ($oppGoalie['isBackToBack'] ?? null) : null;
            @endphp
            @if($oppGoalie || $nhlOpponent)
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Matchup</div>
                    <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-2.5 space-y-1.5">
                        @if(is_array($oppGoalie) && ! empty($oppGoalie['name']))
                            <div class="text-card text-text truncate">
                                vs {{ $oppGoalie['name'] }}
                                @if(! empty($oppGoalie['savePct']))
                                    <span class="text-text-mid font-mono">· {{ number_format((float) $oppGoalie['savePct'], 3) }}</span>
                                @endif
                                @if($nhlOpponent) · <span class="text-text-mid font-mono">{{ $nhlOpponent }}</span>@endif
                            </div>
                        @elseif($nhlOpponent)
                            <div class="text-card text-text truncate">
                                vs <span class="font-mono">{{ $nhlOpponent }}</span>
                            </div>
                        @endif
                        @if($nhlVenue)
                            <div class="text-meta text-text-mid">{{ $nhlVenue }}</div>
                        @endif
                        @if($goalieTag !== 'NEUTRAL' || $goalieB2B === true)
                            <div class="flex flex-wrap items-center gap-1.5">
                                @if($goalieTag !== 'NEUTRAL')
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                        text-nano uppercase tracking-widest font-semibold {{ $goalieTagClasses }}">
                                        {{ $goalieTag }} goalie
                                    </span>
                                @endif
                                @if($goalieB2B === true)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                        text-nano uppercase tracking-widest font-semibold
                                        bg-amber/15 text-amber border-amber/40"
                                        title="Opposing goalie started yesterday, fatigued on back-to-back nights">
                                        B2B
                                    </span>
                                @endif
                            </div>
                        @endif
                        @if($ppRole)
                            <div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                    text-nano uppercase tracking-widest font-semibold
                                    bg-green/15 text-green border-green/30">
                                    Power play · {{ $ppRole }}
                                </span>
                            </div>
                        @endif
                    </div>
                </section>
            @endif

            {{-- NHL volume + recent form tiles --}}
            @if(is_numeric($shotsPg) || $recentG !== null || $showXg)
                @php
                    $nhlTileCount = (int) is_numeric($shotsPg)
                                  + (int) ($recentG !== null)
                                  + ($showXg ? ((int) is_numeric($xgPerGame) + (int) is_numeric($xgPerShot)) : 0);
                    // Keep the 2-col layout until we have 3+ tiles, then
                    // bump to a flexible grid so the row stays balanced.
                    $nhlTileCols = $nhlTileCount >= 3 ? $nhlTileCount : 2;
                @endphp
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Volume &amp; Form</div>
                    <div class="grid gap-2" style="grid-template-columns: repeat({{ $nhlTileCols }}, minmax(0, 1fr));">
                        @if(is_numeric($shotsPg))
                            <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">Shots</div>
                                <div class="mt-1 font-mono text-mono-lg text-text leading-none">{{ number_format((float) $shotsPg, 1) }}</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">per game</div>
                            </div>
                        @endif
                        @if($recentG !== null)
                            <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">Recent</div>
                                <div class="mt-1 font-mono text-mono-lg text-text leading-none">{{ (int) $recentG }} G</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">L5</div>
                            </div>
                        @endif
                        @if($showXg && is_numeric($xgPerGame))
                            <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">xG</div>
                                <div class="mt-1 font-mono text-mono-lg text-text leading-none">{{ number_format((float) $xgPerGame, 2) }}</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">per game</div>
                            </div>
                        @endif
                        @if($showXg && is_numeric($xgPerShot))
                            <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">xG</div>
                                <div class="mt-1 font-mono text-mono-lg text-text leading-none">{{ number_format((float) $xgPerShot, 3) }}</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">per shot</div>
                            </div>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Line Chemistry, NHL only. Rudebets projects skaters
                 independently; who they skate with largely drives their
                 anytime-goal upside. Null (defensemen, data gap, rookie
                 call-up with no shared sample) hides the whole section.
                 See NhlLineChemistryService for the proxy honesty note. --}}
            @php
                $chem = is_array($item['line_chemistry'] ?? null) ? $item['line_chemistry'] : null;
                $chemTag       = is_array($chem) ? (string) ($chem['chemistry_tag']    ?? '') : '';
                $chemLabel     = is_array($chem) ? (string) ($chem['linemates_label']  ?? '') : '';
                $chemXg60      = is_array($chem) ? ($chem['shared_xg_per_60']        ?? null) : null;
                $chemGames     = is_array($chem) ? ($chem['games_together']          ?? null) : null;
                $chemSource    = is_array($chem) ? (string) ($chem['source_label']     ?? '') : '';
                $chemIsProxy   = $chemSource !== '' && str_starts_with(strtolower($chemSource), 'proxy');

                $chemTagClasses = match($chemTag) {
                    'ELITE'   => 'bg-green/15 text-green border-green/40',
                    'STRONG'  => 'bg-green/10 text-green border-green/25',
                    'COLD'    => 'bg-red/15 text-red border-red/40',
                    'NEUTRAL' => 'bg-slate-mid/60 text-text-mid border-border-soft',
                    default   => 'bg-slate-mid/60 text-text-mid border-border-soft',
                };
                $chemVerdict = match($chemTag) {
                    'ELITE'   => 'Top line in a scoring spot',
                    'STRONG'  => 'Positive scoring driver',
                    'NEUTRAL' => 'Average line output',
                    'COLD'    => "Line hasn't produced lately, fade or wait",
                    default   => null,
                };
            @endphp
            @if(is_array($chem) && $chemTag !== '')
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                        Line Chemistry
                        @if($chemIsProxy)
                            <span class="ml-1 text-text-dim normal-case tracking-normal"
                                  title="NHL's public feed doesn't ship true on-ice xG for trios; this is a per-game xG mean of the current linemates scaled to a per-60 estimate.">
                                · proxy
                            </span>
                        @endif
                    </div>
                    <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 text-center space-y-2">
                        @if($chemLabel !== '')
                            <div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                             text-nano uppercase tracking-widest font-semibold
                                             bg-slate-mid/60 text-text-strong border-border-soft">
                                    {{ $chemLabel }}
                                </span>
                            </div>
                        @endif
                        @if(is_numeric($chemXg60))
                            <div class="font-mono text-mono-xl text-text leading-none">
                                {{ number_format((float) $chemXg60, 1) }}
                                <span class="text-meta text-text-mid font-mono normal-case">xG/60</span>
                            </div>
                        @endif
                        @if(is_numeric($chemGames))
                            <div class="text-meta text-text-mid">{{ (int) $chemGames }} games together</div>
                        @endif
                        <div>
                            <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                         text-nano uppercase tracking-widest font-semibold {{ $chemTagClasses }}">
                                {{ $chemTag }}
                            </span>
                        </div>
                        @if($chemVerdict !== null)
                            <div class="text-meta text-text-strong">{{ $chemVerdict }}</div>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Breakdown --}}
            @if($breakdown !== [])
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Breakdown</div>
                    <ul class="rounded-r10 border border-border-soft bg-slate/40 divide-y divide-border-soft">
                        @foreach($breakdown as $row)
                            @php
                                $label = is_array($row) ? (string) ($row['label'] ?? '') : '';
                                $delta = is_array($row) ? ($row['delta'] ?? null) : null;
                            @endphp
                            @if($label !== '')
                                <li class="flex items-center justify-between px-3 py-2">
                                    <span class="min-w-0 pr-3">
                                        <span class="block text-meta text-text-strong">{{ $label }}</span>
                                        @if (is_array($row) && ! empty($row['detail']))
                                            <span class="block font-mono text-mono-xs text-text-dim truncate">{{ $row['detail'] }}</span>
                                        @endif
                                    </span>
                                    <span class="font-mono text-mono-sm {{ is_numeric($delta) && (float) $delta > 0 ? 'text-green' : ((float) ($delta ?? 0) < 0 ? 'text-red' : 'text-text-mid') }}">
                                        {{ $fmtDelta($delta) }}
                                    </span>
                                </li>
                            @endif
                        @endforeach
                    </ul>
                </section>
            @endif
        @endif

        {{-- =====================================================================
             NBA branch, minimal v1 analysis panel. First-basket + 20+ points
             probabilities, starting-lineup pill, volume tiles, and the score
             breakdown. Depth sections (opponent DRtg, usage trends) ship in
             a follow-up, rendering them now would be fiction, not analysis.
             ===================================================================== --}}
        @if($isNba)
            @php
                $fbProb         = $nba['firstBasketProbPercent'] ?? null;
                $twentyProb     = $nba['twentyPointProb']        ?? null;
                $isStarterPill  = (bool) ($nba['startingLineup'] ?? ($item['is_starter'] ?? false));
                $usage          = $item['usage_rate']       ?? null;
                $fga            = $item['fga_per_game']     ?? null;
                $mpg            = $item['minutes_per_game'] ?? null;
                $ppgNba         = $item['ppg']              ?? null;
                $nbaOpp         = $item['opponent']
                                  ?? ($isHome ? ($game['away_team'] ?? null) : ($game['home_team'] ?? null));
                $nbaVenue       = $game['venue'] ?? null;
                $pace           = $game['implied_pace'] ?? null;
            @endphp

            {{-- Matchup card --}}
            @if($nbaOpp || $nbaVenue || is_numeric($pace))
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Matchup</div>
                    <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-2.5 space-y-1.5">
                        @if($nbaOpp)
                            <div class="text-card text-text truncate">
                                {{ (bool) ($item['is_home'] ?? false) ? 'vs' : '@' }}
                                <span class="font-mono">{{ $nbaOpp }}</span>
                            </div>
                        @endif
                        @if($nbaVenue)
                            <div class="text-meta text-text-mid">{{ $nbaVenue }}</div>
                        @endif
                        <div class="flex flex-wrap items-center gap-1.5">
                            @if($isStarterPill)
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                    text-nano uppercase tracking-widest font-semibold
                                    bg-green/15 text-green border-green/30"
                                    title="Projected starter, top-5 by minutes-per-game on team">
                                    Starting lineup
                                </span>
                            @endif
                            @if(is_numeric($pace))
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                    text-nano uppercase tracking-widest font-semibold
                                    bg-slate-mid/60 text-text-mid border-border-soft"
                                    title="Vegas-implied pace proxy from total, ~100 is league avg">
                                    Pace {{ number_format((float) $pace, 1) }}
                                </span>
                            @endif
                        </div>
                    </div>
                </section>
            @endif

            {{-- Probabilities --}}
            @if(is_numeric($fbProb) || is_numeric($twentyProb))
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                        Market Probabilities
                        <span class="ml-1 text-text-dim normal-case tracking-normal"
                              title="First-basket probability is a usage-weighted proxy, we don't model the opening tip. 20+ Pts projects from minutes × PPG × role.">
                            · proxy
                        </span>
                    </div>
                    <div class="grid gap-2" style="grid-template-columns: repeat({{ (int) is_numeric($fbProb) + (int) is_numeric($twentyProb) }}, minmax(0, 1fr));">
                        @if(is_numeric($fbProb))
                            <div class="rounded-r10 border border-border-soft bg-slate/40 px-2.5 py-3 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">First Basket</div>
                                <div class="mt-1 font-mono text-mono-xl text-green leading-none">{{ number_format((float) $fbProb, 1) }}%</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">
                                    Fair {{ \App\Support\MoneylineMath::probabilityToAmericanOdds(((float) $fbProb) / 100.0) }}
                                </div>
                            </div>
                        @endif
                        @if(is_numeric($twentyProb))
                            <div class="rounded-r10 border border-border-soft bg-slate/40 px-2.5 py-3 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">20+ Points</div>
                                <div class="mt-1 font-mono text-mono-xl text-text leading-none">{{ number_format((float) $twentyProb, 1) }}%</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">O 19.5</div>
                            </div>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Volume tiles --}}
            @php
                $nbaTiles = [];
                if (is_numeric($ppgNba)) { $nbaTiles[] = ['label' => 'PPG', 'value' => number_format((float) $ppgNba, 1), 'sub' => 'per game']; }
                if (is_numeric($fga))    { $nbaTiles[] = ['label' => 'FGA', 'value' => number_format((float) $fga, 1),    'sub' => 'per game']; }
                if (is_numeric($mpg))    { $nbaTiles[] = ['label' => 'MIN', 'value' => number_format((float) $mpg, 1),    'sub' => 'per game']; }
                if (is_numeric($usage))  { $nbaTiles[] = ['label' => 'USG', 'value' => number_format((float) $usage, 1).'%', 'sub' => 'usage']; }
            @endphp
            @if($nbaTiles !== [])
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Volume &amp; Role</div>
                    <div class="grid gap-2" style="grid-template-columns: repeat({{ count($nbaTiles) }}, minmax(0, 1fr));">
                        @foreach($nbaTiles as $tile)
                            <div class="rounded-r10 border border-border-soft bg-slate-mid/40 px-2.5 py-2 text-center">
                                <div class="text-nano uppercase tracking-widest text-text-dim">{{ $tile['label'] }}</div>
                                <div class="mt-1 font-mono text-mono-lg text-text leading-none">{{ $tile['value'] }}</div>
                                <div class="mt-1 text-nano uppercase tracking-widest text-text-dim">{{ $tile['sub'] }}</div>
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            {{-- Breakdown --}}
            @if($breakdown !== [])
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Breakdown</div>
                    <ul class="rounded-r10 border border-border-soft bg-slate/40 divide-y divide-border-soft">
                        @foreach($breakdown as $row)
                            @php
                                $label = is_array($row) ? (string) ($row['label'] ?? '') : '';
                                $delta = is_array($row) ? ($row['delta'] ?? null) : null;
                            @endphp
                            @if($label !== '')
                                <li class="flex items-center justify-between px-3 py-2">
                                    <span class="min-w-0 pr-3">
                                        <span class="block text-meta text-text-strong">{{ $label }}</span>
                                        @if (is_array($row) && ! empty($row['detail']))
                                            <span class="block font-mono text-mono-xs text-text-dim truncate">{{ $row['detail'] }}</span>
                                        @endif
                                    </span>
                                    <span class="font-mono text-mono-sm {{ is_numeric($delta) && (float) $delta > 0 ? 'text-green' : ((float) ($delta ?? 0) < 0 ? 'text-red' : 'text-text-mid') }}">
                                        {{ $fmtDelta($delta) }}
                                    </span>
                                </li>
                            @endif
                        @endforeach
                    </ul>
                </section>
            @endif
        @endif

        {{-- Home Plate Umpire, MLB branch. Dark-shippable: the service
             returns null when the `features.mlb_umpire_panel` flag is OFF,
             and the slate payload carries `umpire: null`, so this entire
             section vanishes until opening day flips the flag. Rendered
             AFTER the Matchup block and BEFORE the Baseline Profile block
             (which is NFL-only today, so effectively "at the bottom of
             the MLB panel"). --}}
        @php
            $umpire = (! $isNfl && ! $isNhl && ! $isNba && is_array($game['umpire'] ?? null))
                ? $game['umpire']
                : null;
            $umpireFlagEnabled = (bool) config('scoutedge.features.mlb_umpire_panel', false);
            $showUmpire = $umpireFlagEnabled && is_array($umpire);
            $umpireTag  = $showUmpire ? (string) ($umpire['tendencyTag'] ?? 'NEUTRAL') : 'NEUTRAL';
            $umpireTagClasses = match($umpireTag) {
                'PITCHER_FRIENDLY' => 'bg-red/15 text-red border-red/40',
                'HITTER_FRIENDLY'  => 'bg-green/15 text-green border-green/40',
                default            => 'bg-slate-mid/60 text-text-mid border-border-soft',
            };
            // Rate-shape helper: 0.246 → "24.6%".
            $fmtPct = function ($v): string {
                if (! is_numeric($v)) return '-';
                return number_format(((float) $v) * 100.0, 1).'%';
            };
            // Baseball rate, three decimals, no leading zero. ".292".
            $fmtBabip = function ($v): string {
                if (! is_numeric($v)) return '-';
                $s = number_format((float) $v, 3, '.', '');
                return ($s !== '' && $s[0] === '0') ? substr($s, 1) : $s;
            };
        @endphp

        {{-- Matchup, MLB branch. --}}
        @if(! $isNfl && ! $isNhl && ! $isNba)
            @if($oppPitcher || $awayTeam !== '' || $weather)
                <section class="mb-4">
                    <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Matchup</div>
                    <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-2.5 space-y-1.5">
                        @if($oppPitcher)
                            <div class="text-card text-text truncate">
                                vs {{ $oppPitcher }}@if($oppPitcherHand) <span class="text-text-mid">[{{ $oppPitcherHand }}]</span>@endif@if($awayTeam !== '') · <span class="text-text-mid">{{ $awayTeam }}</span>@endif
                            </div>
                        @endif
                        @if($parkName)
                            <div class="text-meta text-text-mid">
                                {{ $parkName }}@if($parkIndex !== null && $parkIndex !== 100) · <span class="font-mono">Park HR idx {{ $parkIndex }}</span>@endif
                            </div>
                        @endif
                        @if($pitcherTag && $pitcherTag !== 'NEUTRAL')
                            <div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                                    text-nano uppercase tracking-widest font-semibold {{ $pitcherTagClasses }}">
                                    {{ $pitcherTag }}@if(is_numeric($oppPitcherHr9)) · {{ number_format((float) $oppPitcherHr9, 2) }} HR/9 @if($batterHand) vs {{ $batterHand }}HB @endif@endif
                                </span>
                            </div>
                        @endif
                        @if(is_array($weather))
                            @php
                                $temp = $weather['temperature_f'] ?? null;
                                $wind = $weather['wind_mph'] ?? null;
                                $windDir = $weather['wind_direction'] ?? null;
                            @endphp
                            @if($temp !== null || $wind !== null)
                                <div class="text-meta text-text-mid font-mono">
                                    @if($temp !== null)
                                        {{ (int) $temp }}&deg;F
                                    @endif
                                    @if($wind !== null)
                                        · wind {{ (int) $wind }}mph
                                        @if($windDir) {{ $windDir }} @endif
                                    @endif
                                </div>
                            @endif
                        @endif
                        @if($handEdge)
                            <div>
                                <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                                    text-nano uppercase tracking-widest font-mono
                                    bg-amber/10 text-amber border border-amber/30">
                                    {{ $handEdge }}
                                </span>
                            </div>
                        @endif
                    </div>
                </section>
            @endif
        @endif

        {{-- Home Plate Umpire, MLB branch. Gated by BOTH the config flag
             AND a non-null DTO on the payload (defense-in-depth: a stale
             pre-v18 slate cache that lacks the key still renders cleanly).
             The three rate tiles echo season-level tendencies; the pill +
             verdict call the matchup edge out loud. --}}
        @if($showUmpire)
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                    Home Plate Umpire
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 space-y-2.5">
                    <div class="text-card text-text truncate">
                        {{ (string) ($umpire['name'] ?? 'Unknown') }}
                    </div>

                    {{-- Three inline rate tiles ---------------------------- --}}
                    <div class="flex items-stretch gap-2">
                        <div class="flex-1 rounded-r7 border border-border-soft bg-slate/30 px-2 py-1.5 text-center">
                            <div class="text-nano uppercase tracking-widest text-text-dim">K%</div>
                            <div class="font-mono text-mono-sm text-text">{{ $fmtPct($umpire['kRate'] ?? null) }}</div>
                        </div>
                        <div class="flex-1 rounded-r7 border border-border-soft bg-slate/30 px-2 py-1.5 text-center">
                            <div class="text-nano uppercase tracking-widest text-text-dim">BB%</div>
                            <div class="font-mono text-mono-sm text-text">{{ $fmtPct($umpire['bbRate'] ?? null) }}</div>
                        </div>
                        <div class="flex-1 rounded-r7 border border-border-soft bg-slate/30 px-2 py-1.5 text-center">
                            <div class="text-nano uppercase tracking-widest text-text-dim">BABIP</div>
                            <div class="font-mono text-mono-sm text-text">{{ $fmtBabip($umpire['babipAllowed'] ?? null) }}</div>
                        </div>
                    </div>

                    {{-- Tendency pill ------------------------------------- --}}
                    <div>
                        <span class="inline-flex items-center px-2 py-0.5 rounded-r7 border
                            text-nano uppercase tracking-widest font-semibold {{ $umpireTagClasses }}">
                            {{ str_replace('_', ' ', $umpireTag) }}
                        </span>
                    </div>

                    @if(is_string($umpire['verdict'] ?? null) && $umpire['verdict'] !== '')
                        <div class="text-meta text-text-strong">{{ $umpire['verdict'] }}</div>
                    @endif

                    @if(is_numeric($umpire['gamesSample'] ?? null))
                        <div class="text-nano text-text-dim">
                            Sample · {{ (int) $umpire['gamesSample'] }} game{{ (int) $umpire['gamesSample'] === 1 ? '' : 's' }}
                            @if(! empty($umpire['sourceLabel']))
                                · {{ $umpire['sourceLabel'] }}
                            @endif
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Score breakdown --------------------------------------------- --}}
        @if($breakdown !== [])
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Score Breakdown</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 divide-y divide-border">
                    @foreach($breakdown as $row)
                        @php
                            $label = (string) ($row['label'] ?? '');
                            $delta = $row['delta'] ?? null;
                            $isNeg = is_numeric($delta) && (float) $delta < 0;
                            $isPos = is_numeric($delta) && (float) $delta > 0;
                            $deltaTone = $isNeg ? 'text-red' : ($isPos ? 'text-green' : 'text-text');
                        @endphp
                        <div class="flex items-center justify-between px-3 py-2 text-meta">
                            <span class="min-w-0 pr-3">
                                <span class="block text-text-strong truncate">{{ $label }}</span>
                                @if (! empty($row['detail']))
                                    <span class="block font-mono text-mono-xs text-text-dim truncate">{{ $row['detail'] }}</span>
                                @endif
                            </span>
                            <span class="font-mono {{ $deltaTone }}">{{ $fmtDelta($delta) }}</span>
                        </div>
                    @endforeach
                    @if(is_numeric($score))
                        <div class="flex items-center justify-between px-3 py-2 text-card font-semibold bg-slate/60">
                            <span class="text-text uppercase tracking-widest text-eyebrow">TOTAL</span>
                            <span class="font-mono {{ $scoreTone }}">{{ (int) $score }}</span>
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Pitcher arsenal (MLB only, NFL has no analogue with the
             current NflTodaySlateService payload; skip entirely for NFL). --}}
        @if(! $isNfl && ! $isNhl && ! $isNba && $arsenalPitches !== [])
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                    Pitcher Arsenal
                    @if($oppPitcher), {{ $oppPitcher }} @endif
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 divide-y divide-border">
                    @foreach($arsenalPitches as $pitch)
                        @php
                            $pn   = (string) ($pitch['name'] ?? '');
                            $use  = $pitch['usage'] ?? null;
                            $hr9p = $pitch['hrPer9'] ?? null;
                        @endphp
                        <div class="flex items-center justify-between gap-2 px-3 py-2 text-meta">
                            <span class="text-text-strong truncate">{{ $pn }}</span>
                            <div class="flex items-center gap-4 shrink-0 font-mono text-text-mid">
                                <span>{{ is_numeric($use) ? number_format((float) $use, 0) . '%' : '-' }}</span>
                                <span>HR/9 {{ $hr9p === null ? '-' : number_format((float) $hr9p, 2) }}</span>
                            </div>
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Usage Trend, NFL. Two mini horizontal bars (snap share, target
             share) with a trend arrow comparing the rolling L3 average
             against the season baseline. Snap share is the strongest
             single predictor of prop opportunity; target share tells us
             how much of the passing pie the player actually sees. Both
             fields are proxies derived from the gamelog, see
             NflUsageTrendService for the data-honesty caveats.

             The section only renders when the service returned a usable
             DTO AND we have at least a snap number for the current
             window. Target share drops out silently for QBs / rush-only
             RBs (whose feed carries no target column). --}}
        @php
            $usageTrend     = is_array($item['usage_trend'] ?? null) ? $item['usage_trend'] : null;
            $snapL3         = is_array($usageTrend) ? ($usageTrend['snap_share_l3']     ?? null) : null;
            $snapSeason     = is_array($usageTrend) ? ($usageTrend['snap_share_season'] ?? null) : null;
            $tgtL3          = is_array($usageTrend) ? ($usageTrend['target_share_l3']     ?? null) : null;
            $tgtSeason      = is_array($usageTrend) ? ($usageTrend['target_share_season'] ?? null) : null;
            $usageGames     = is_array($usageTrend) ? ($usageTrend['games_sample']       ?? null) : null;

            // Trend arrow helper: >= +2pp = up, <= -2pp = down, else flat.
            // 2 percentage points is the smallest shift worth flagging,
            // tighter and the arrow flips on normal week-to-week noise.
            $usageArrow = function ($recent, $base): array {
                if (! is_numeric($recent) || ! is_numeric($base)) {
                    return ['glyph' => '', 'tone' => 'text-text-mid', 'delta' => null];
                }
                $delta = (float) $recent - (float) $base;
                if ($delta >= 0.02) {
                    return ['glyph' => '▲', 'tone' => 'text-green', 'delta' => $delta];
                }
                if ($delta <= -0.02) {
                    return ['glyph' => '▼', 'tone' => 'text-red', 'delta' => $delta];
                }
                return ['glyph' => '●', 'tone' => 'text-text-mid', 'delta' => $delta];
            };
        @endphp
        @if($isNfl && is_numeric($snapL3) && is_numeric($snapSeason))
            @php
                $snapArrow = $usageArrow($snapL3, $snapSeason);
                $tgtArrow  = (is_numeric($tgtL3) && is_numeric($tgtSeason))
                    ? $usageArrow($tgtL3, $tgtSeason)
                    : null;
            @endphp
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">
                    Usage Trend
                    <span class="ml-1 text-text-dim normal-case tracking-normal" title="ESPN's public feed does not expose true snap counts; this is a position-weighted proxy derived from gamelog touches (attempts, carries, receptions, targets).">
                        · proxy
                    </span>
                </div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 space-y-3">

                    {{-- Snap share row ---------------------------------- --}}
                    <div>
                        <div class="flex items-baseline justify-between gap-2">
                            <span class="text-meta text-text-strong">Snap Share · L3</span>
                            <span class="font-mono text-mono-sm text-text">
                                {{ number_format((float) $snapL3 * 100, 0) }}%
                                <span class="{{ $snapArrow['tone'] }}">{{ $snapArrow['glyph'] }}</span>
                                <span class="text-text-mid">{{ number_format((float) $snapSeason * 100, 0) }}% szn</span>
                            </span>
                        </div>
                        <div class="mt-1.5 h-1.5 rounded-full bg-slate-mid/60 overflow-hidden" aria-hidden="true">
                            <div class="h-full rounded-full {{ (float) $snapL3 >= 0.6 ? 'bg-green' : ((float) $snapL3 >= 0.3 ? 'bg-amber' : 'bg-slate-mid') }} transition-[width] duration-500"
                                 style="width: {{ number_format(max(0.02, (float) $snapL3) * 100, 0) }}%"></div>
                        </div>
                    </div>

                    {{-- Target share row (nullable) ----------------------- --}}
                    @if($tgtArrow !== null)
                        <div>
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-meta text-text-strong">Target Share · L3</span>
                                <span class="font-mono text-mono-sm text-text">
                                    {{ number_format((float) $tgtL3 * 100, 0) }}%
                                    <span class="{{ $tgtArrow['tone'] }}">{{ $tgtArrow['glyph'] }}</span>
                                    <span class="text-text-mid">{{ number_format((float) $tgtSeason * 100, 0) }}% szn</span>
                                </span>
                            </div>
                            <div class="mt-1.5 h-1.5 rounded-full bg-slate-mid/60 overflow-hidden" aria-hidden="true">
                                <div class="h-full rounded-full {{ (float) $tgtL3 >= 0.22 ? 'bg-green' : ((float) $tgtL3 >= 0.14 ? 'bg-amber' : 'bg-slate-mid') }} transition-[width] duration-500"
                                     style="width: {{ number_format(max(0.02, (float) $tgtL3) * 100, 0) }}%"></div>
                            </div>
                        </div>
                    @endif

                    @if(is_numeric($usageGames))
                        <div class="text-nano text-text-dim">
                            Sample · {{ (int) $usageGames }} game{{ (int) $usageGames === 1 ? '' : 's' }} · proxy from gamelog touches
                        </div>
                    @endif
                </div>
            </section>
        @endif

        {{-- Recent form, NFL branch. Two flat @if statements instead of
             an @if/@else pair so Livewire's blade compiler doesn't split
             the matching PHP if/else across marker-wrapped scopes. --}}
        @if($isNfl && $recentTd !== null)
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Recent Form, Last 3 Games</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3">
                    <div class="flex items-baseline gap-4 font-mono">
                        <div>
                            <div class="text-nano uppercase text-text-dim tracking-widest">TD</div>
                            <div class="mt-0.5 text-mono-lg text-text">{{ (int) $recentTd }}</div>
                        </div>
                    </div>
                </div>
            </section>
        @endif

        {{-- Baseline Profile, NFL. Five progress bars turn the numbers we
             already fetch into a Venom-style at-a-glance snapshot. Each
             bar scales to a "reasonable" elite ceiling so filled = strong
             signal. Rows drop out when their underlying metric is null,
             so a data-gap player renders a sparser but still coherent
             panel. --}}
        @php
            $tdScoreVal   = $td['score'] ?? null;
            $teamImplied  = $item['team_implied'] ?? null;

            // Barks the row config. `label`, `value` (formatted), `fill`
            // (0..1 clamp for the width), `hint` (optional). Rows with
            // fill === null are dropped from the render.
            $baselineRows = [];

            if (is_numeric($tdScoreVal)) {
                $baselineRows[] = [
                    'label' => 'TD Score',
                    'value' => (int) $tdScoreVal.' / 100',
                    'fill'  => max(0.02, min(1.0, (int) $tdScoreVal / 100)),
                    'hint'  => 'Composite grade, position, matchup, role, form',
                ];
            }
            if (is_numeric($rzXtd)) {
                $baselineRows[] = [
                    'label' => 'RZ Expected TDs',
                    'value' => number_format((float) $rzXtd, 2).'/g'.(is_numeric($rzXtdShare) ? ' · '.(int) round((float) $rzXtdShare * 100).'% of team' : ''),
                    'fill'  => max(0.02, min(1.0, (float) $rzXtd / 1.0)),
                    'hint'  => 'Red-zone targets and carries weighted by how often a look from that spot scores (nflverse play-by-play)',
                ];
            }
            if (is_numeric($rzInside10)) {
                $baselineRows[] = [
                    'label' => 'Inside the 10',
                    'value' => number_format((float) $rzInside10, 1).' looks/g',
                    'fill'  => max(0.02, min(1.0, (float) $rzInside10 / 3.0)),
                    'hint'  => 'Targets plus carries inside the opponent 10',
                ];
            }
            if (is_numeric($rzTouches)) {
                $baselineRows[] = [
                    'label' => 'Red-Zone Role',
                    'value' => number_format((float) $rzTouches, 1).' tch/g',
                    'fill'  => max(0.02, min(1.0, (float) $rzTouches / 5.0)),
                    'hint'  => 'Total red-zone touches per game',
                ];
            }
            if (is_numeric($rzTargets)) {
                $baselineRows[] = [
                    'label' => 'RZ Target Share',
                    'value' => number_format((float) $rzTargets, 1).' tgt/g',
                    'fill'  => max(0.02, min(1.0, (float) $rzTargets / 3.0)),
                    'hint'  => 'Targets inside the 20, passing-game red-zone role',
                ];
            }
            if (is_numeric($rzCarries)) {
                $baselineRows[] = [
                    'label' => 'RZ Carries',
                    'value' => number_format((float) $rzCarries, 1).' car/g',
                    'fill'  => max(0.02, min(1.0, (float) $rzCarries / 3.0)),
                    'hint'  => 'Carries inside the 20, TD equity via the ground',
                ];
            }
            if (is_numeric($teamImplied)) {
                $baselineRows[] = [
                    'label' => 'Vegas Implied',
                    'value' => number_format((float) $teamImplied, 1).' pts',
                    'fill'  => max(0.02, min(1.0, (float) $teamImplied / 35.0)),
                    'hint'  => 'Team-implied points from over/under + spread',
                ];
            }
        @endphp
        @if($isNfl && $baselineRows !== [])
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Baseline Profile</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 space-y-3">
                    @foreach($baselineRows as $row)
                        @php
                            // Green fill above 60% of the elite ceiling,
                            // amber 30-60%, dim slate below.
                            $tone = $row['fill'] >= 0.60 ? 'bg-green'
                                  : ($row['fill'] >= 0.30 ? 'bg-amber' : 'bg-slate-mid');
                        @endphp
                        <div>
                            <div class="flex items-baseline justify-between gap-2">
                                <span class="text-meta text-text-strong">{{ $row['label'] }}</span>
                                <span class="font-mono text-mono-sm text-text">{{ $row['value'] }}</span>
                            </div>
                            <div class="mt-1.5 h-1.5 rounded-full bg-slate-mid/60 overflow-hidden" aria-hidden="true">
                                <div class="h-full rounded-full {{ $tone }} transition-[width] duration-500"
                                     style="width: {{ number_format($row['fill'] * 100, 0) }}%"></div>
                            </div>
                            @if(! empty($row['hint']))
                                <div class="mt-1 text-nano text-text-dim">{{ $row['hint'] }}</div>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Recent form, MLB branch. --}}
        @if(! $isNfl && ! $isNhl && ! $isNba && $recentHr !== null)
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Recent Form, Last 10 Games</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3">
                    <div class="flex items-baseline gap-4 font-mono">
                        <div>
                            <div class="text-nano uppercase text-text-dim tracking-widest">HR</div>
                            <div class="mt-0.5 text-mono-lg text-text">{{ (int) $recentHr }}</div>
                        </div>
                        @if(isset($hr['recentSlg']) && is_numeric($hr['recentSlg']))
                            <div>
                                <div class="text-nano uppercase text-text-dim tracking-widest">SLG</div>
                                <div class="mt-0.5 text-mono-lg text-text">{{ $fmtRate($hr['recentSlg']) }}</div>
                            </div>
                        @endif
                    </div>
                </div>
            </section>
        @endif

        {{-- Splits, MLB only. TdScore doesn't carry per-position
             TDs-allowed detail today (aggregate rank renders in the matchup
             pill), so the NFL branch omits this section entirely. --}}
        @if(! $isNfl && ! $isNhl && ! $isNba && $splitOps !== null)
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Splits, This Season</div>
                <div class="rounded-r10 border border-border-soft bg-slate/40 px-3 py-3 font-mono text-meta text-text">
                    @if($oppPitcherHand)
                        vs {{ $oppPitcherHand }}HP · <span class="text-text-strong">{{ $fmtRate($splitOps) }} OPS</span>
                    @else
                        Platoon OPS · <span class="text-text-strong">{{ $fmtRate($splitOps) }}</span>
                    @endif
                </div>
            </section>
        @endif

        {{-- Top modifiers (legacy probability lifts) -------------------- --}}
        @if($topModifiers !== [])
            <section class="mb-4">
                <div class="text-eyebrow uppercase text-text-mid tracking-widest mb-2">Aligned Factors</div>
                <div class="flex flex-wrap gap-1.5">
                    @foreach($topModifiers as $mod)
                        <span class="inline-flex items-center px-2 py-0.5 rounded-r7
                            text-nano uppercase tracking-widest
                            bg-slate-mid/70 text-text-mid border border-border-soft">
                            {{ $mod }}
                        </span>
                    @endforeach
                </div>
            </section>
        @endif

        {{-- Flag CTA ---------------------------------------------------- --}}
        <div class="mt-6">
            <a
                href="{{ $flagHref }}"
                wire:navigate
                class="w-full inline-flex items-center justify-center gap-2 px-4 py-2.5 rounded-r10
                       text-card uppercase tracking-widest font-semibold
                       bg-green/15 text-green border border-green/40
                       hover:bg-green/25 hover:border-green/60
                       transition-colors
                       focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green"
            >
                <span aria-hidden="true">+</span>
                <span>Flag this player</span>
            </a>
        </div>
    </aside>
</div>
