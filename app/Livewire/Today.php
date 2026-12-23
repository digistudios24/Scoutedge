<?php

namespace App\Livewire;

use App\Support\MoneylineMath;
use App\Services\Picks\PickInsightService;
use App\Services\Correlation\CorrelationService;
use App\Services\NbaTodaySlate\NbaTodaySlateService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use App\Services\Watchlist\WatchlistService;
use Carbon\CarbonImmutable;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Today — the owner's daily discovery slate.
 *
 * Reads TodaySlateService for the current date and renders a game-grouped
 * list of hitters with their computed HR-prop probability. "Flag" button on
 * each row jumps to /flags/new with query-string prefills so FlagLog::mount()
 * can pre-fill player + team + mlb_id and kick its analytics fetches.
 *
 * Route `/today` is behind `['auth','owner']`; mount() adds a defense-in-depth
 * 403 in line with the rest of the owner surfaces.
 *
 * Only MLB is implemented for now. NBA / NFL chips are visible-but-disabled
 * so the surface reads as intentional.
 *
 * Filter + sort layer: `$minScore` and `$sortBy` gate the picks *after* the
 * TodaySlateService cache lookup, so the 30-min cache is preserved across
 * different filter states — flipping the slider does not invalidate it.
 */
#[Layout('layouts.owner-desktop')]
#[Title("Today's slate · ScoutEdge")]
#[Lazy]
class Today extends Component
{
    /**
     * Livewire renders this synchronously on the initial page hit, then
     * fires a second request to hydrate the real render(). The user sees
     * a themed skeleton immediately instead of waiting for the whole
     * BatterProfile / vegas / lineup fetch chain to finish behind a bare
     * blue progress bar.
     *
     * Tell Livewire NOT to reuse this placeholder when a `wire:navigate`
     * lands on Today again — otherwise switching sports would flash the
     * MLB skeleton in place of the NFL one. This still hydrates in one
     * extra round-trip; the point is what the user SEES during that trip.
     */
    public function placeholder(): View
    {
        return view('livewire.today-placeholder', [
            'sport' => request()->query('sport', 'MLB'),
        ]);
    }

    /**
     * Sport toggle. 'MLB' hits TodaySlateService (HR picks); 'NFL' hits
     * NflTodaySlateService (Anytime-TD picks). Any other value collapses
     * to an empty slate.
     */
    public string $sport = 'MLB';

    /** Sports the toggle acts on today. */
    private const SUPPORTED_SPORTS = ['MLB', 'NBA', 'NFL', 'NHL'];

    /**
     * NFL prop-market tab. ANY_TD is the default and uses TdScore as-is.
     * RUSH_YDS filters to RB/QB and re-sorts so red-zone carry role
     * matters more than pure TD probability — the market signal for a
     * rushing-yards prop is volume. REC_YDS does the same for WR/TE and
     * red-zone target share. Ignored when sport = MLB.
     */
    public string $nflMarket = 'ANY_TD';

    private const NFL_MARKETS = ['ANY_TD', 'RUSH_YDS', 'REC_YDS'];

    public function setNflMarket(string $market): void
    {
        $this->nflMarket = in_array($market, self::NFL_MARKETS, true) ? $market : 'ANY_TD';
        unset($this->topPicks);
    }

    /**
     * Whether the given NFL player row belongs on the currently-selected
     * prop-market tab. Position-based filter — anytime-TD spans every
     * skill position, rushing yards means RB/QB, receptions means WR/TE.
     * Called from both topPicks() and the game-grouped render helper.
     */
    /**
     * Cache key for the current sport's slate "first-built" timestamp.
     * Lives next to the slate itself (<slate_key>:t) and TTLs together.
     * Used by `slateFreshness()` to render the "updated N ago" chip
     * on /today; silently returns a null freshness when the sibling
     * entry doesn't exist yet (e.g. first load after cache clear).
     */
    private function slateStampCacheKey(): string
    {
        $day = now(config('app.timezone'))->format('Ymd');
        $prefix = match ($this->sport) {
            'NBA'   => 'nba.today_slate',
            'NFL'   => 'nfl.slate',
            'NHL'   => 'nhl.today_slate',
            default => 'today_slate.mlb',
        };
        return \App\Support\CacheSchema::key($prefix, $day).':t';
    }

    /**
     * Human-readable age of the current slate's cache entry. Reads the
     * sibling `:t` key stamped on first build. Returns null when the
     * slate hasn't been built yet (empty state) or the sibling key
     * never got written (e.g. pre-feature cache). The view's chip is
     * guarded on this being non-null.
     */
    #[Computed]
    public function slateFreshness(): ?string
    {
        try {
            $t = \Illuminate\Support\Facades\Cache::get($this->slateStampCacheKey());
        } catch (\Throwable) {
            return null;
        }
        if (! is_int($t)) {
            return null;
        }
        $diff = max(0, time() - $t);
        if ($diff < 60)   return 'just now';
        if ($diff < 3600) return floor($diff / 60).'m ago';
        return floor($diff / 3600).'h ago';
    }

    private function matchesNflMarket(array $player): bool
    {
        $pos = strtoupper((string) ($player['position'] ?? ''));
        return match ($this->nflMarket) {
            'RUSH_YDS' => in_array($pos, ['RB', 'QB', 'FB'], true),
            'REC_YDS'  => in_array($pos, ['WR', 'TE', 'RB'], true),
            default    => true,
        };
    }

    /**
     * Filter a game's player list to those on the current NFL prop-market
     * tab. Kept as a public helper so the Blade view can call it without
     * duplicating logic. MLB path passes through unchanged.
     *
     * @param  array<int, array<string, mixed>>  $players
     * @return array<int, array<string, mixed>>
     */
    public function playersForCurrentMarket(array $players): array
    {
        if ($this->sport !== 'NFL' || $this->nflMarket === 'ANY_TD') {
            return $players;
        }
        return array_values(array_filter($players, fn($p) => is_array($p) && $this->matchesNflMarket($p)));
    }

    /**
     * Market-adjusted composite score used for the podium sort. Baseline
     * = the sport's default score (hrScore.score for MLB, tdScore.score
     * for NFL). NFL Rush-Yards / Rec-Yards tabs re-weight so the podium
     * surfaces players whose PROFILE fits that market, not just anyone
     * with a good anytime-TD grade:
     *
     *   RUSH_YDS = 0.4*tdScore + 15*rz_carries/g + 1.5*team_implied
     *   REC_YDS  = 0.4*tdScore + 15*rz_targets/g + 1.5*team_implied
     *
     * A goal-line back with 3 RZ carries/g on a 27-pt implied team
     * therefore beats a lightly-used slot receiver in a 21-pt game
     * on the Rush-Yards board, even if the anytime-TD scores are close.
     * MLB path returns hrScore.score untouched.
     */
    private function marketAdjustedScore(array $player): ?float
    {
        $base = $this->scoreKeyFor($player, 'score');
        if ($this->sport !== 'NFL' || $this->nflMarket === 'ANY_TD') {
            return $base === null ? null : (float) $base;
        }

        $base = (float) ($base ?? 0.0);
        $implied = (float) ($player['team_implied'] ?? 0.0);
        $rz = is_array($player['redzone'] ?? null) ? $player['redzone'] : [];

        if ($this->nflMarket === 'RUSH_YDS') {
            $rzCarries = (float) ($rz['carry_share'] ?? 0.0);
            return round(0.4 * $base + 15.0 * $rzCarries + 1.5 * $implied, 2);
        }
        if ($this->nflMarket === 'REC_YDS') {
            $rzTargets = (float) ($rz['target_share'] ?? 0.0);
            return round(0.4 * $base + 15.0 * $rzTargets + 1.5 * $implied, 2);
        }
        return $base;
    }

    /**
     * Minimum HrScore.score a pick must have to render (0-100).
     * `0` = show everything (default). Bound to slate-filter-bar slider.
     */
    public int $minScore = 0;

    /**
     * Sort key for each game's picks. One of 'score' | 'recentHr' | 'splitOps'.
     * All three sort DESC (nulls last). Bound to slate-filter-bar dropdown.
     */
    public string $sortBy = 'score';

    /** Allow-list guarding whatever value comes back from the client. */
    private const SORT_KEYS = ['score', 'recentHr', 'splitOps'];

    /**
     * Flat 0..N-1 index across the whole (post-filter, post-sort) slate
     * identifying which pick's analysis drawer is open. Null = closed.
     * `<x-hr-pick-card>` fires `wire:click="analyze({itemIndex})"` with a
     * single flat index; today.blade.php feeds a running counter into each
     * card as it renders.
     */
    public ?int $analyzingIndex = null;

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);

        // Deep-link support: /today?sport=NFL lands on the NFL slate instead
        // of the saved default. Clamped to SUPPORTED_SPORTS so a crafted
        // query string can't drive the component into an invalid state.
        $queried = request()->query('sport');
        if (is_string($queried) && $queried !== '') {
            $candidate = strtoupper(trim($queried));
            if (in_array($candidate, self::SUPPORTED_SPORTS, true)) {
                $this->sport = $candidate;
            }
        }
    }

    /**
     * Return the raw slate straight from TodaySlateService with no filter
     * or sort applied. Kept separate so `slate()` can layer on the view
     * state without hitting the service twice.
     *
     * FAIL-SOFT: any throw from the service (including a poisoned cache
     * unserialize producing `__PHP_Incomplete_Class`, an ESPN 500, or a
     * DTO shape mismatch) is caught, logged, and collapsed to an empty
     * slate. The /today page renders its empty-state card instead of a
     * generic 500. This is the last line of defense — CacheSchema
     * versioning tries to prevent the class of bug up front, but if a
     * stale entry slips through we degrade gracefully instead of
     * blanking the whole page.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function rawSlate(): array
    {
        try {
            $slate = match ($this->sport) {
                'MLB' => app(TodaySlateService::class)->slateFor(),
                'NBA' => (bool) config('scoutedge.features.nba_slate', true)
                            ? app(NbaTodaySlateService::class)->slateFor()
                            : [],
                'NFL' => app(NflTodaySlateService::class)->slateFor(),
                'NHL' => app(NhlTodaySlateService::class)->slateFor(),
                default => [],
            };

            // Stamp first-load time for the "updated N min ago" indicator.
            // Cache::add respects an existing value, so repeated loads
            // within the slate's natural TTL don't drift the number —
            // once a day's slate is cached, the stamp sticks with it.
            // Fail-soft: a cache driver that errors here never breaks
            // the slate itself.
            try {
                \Illuminate\Support\Facades\Cache::add(
                    $this->slateStampCacheKey(),
                    time(),
                    7200, // ~2h, aligned with slate TTLs
                );
            } catch (\Throwable) {
                // Stamping is optional UX. Never let it break rendering.
            }

            return $slate;
        } catch (\Throwable $e) {
            // Loud log so we can grep for this exact prefix and see WHY the
            // slate blanked. Includes exception class, file, line, and the
            // full message — no more "no games" mystery.
            \Illuminate\Support\Facades\Log::error(
                'Today::rawSlate FAIL-SOFT — slate build threw, returning empty',
                [
                    'sport'   => $this->sport,
                    'ex'      => $e::class,
                    'message' => $e->getMessage(),
                    'file'    => $e->getFile().':'.$e->getLine(),
                    'trace'   => collect($e->getTrace())->take(5)->map(fn ($t) =>
                        ($t['file'] ?? '?').':'.($t['line'] ?? '?').' '.($t['function'] ?? '?')
                    )->all(),
                ]
            );

            // Best-effort self-heal: purge poisoned cache entries for this
            // sport AND the day's per-team caches (roster, active, lineup)
            // so the next page load has a real chance to rebuild cleanly.
            try {
                $day = now(config('app.timezone'))->format('Ymd');
                \Illuminate\Support\Facades\Cache::forget(
                    \App\Support\CacheSchema::key(
                        match ($this->sport) {
                            'NBA'   => 'nba.today_slate',
                            'NFL'   => 'nfl.slate',
                            'NHL'   => 'nhl.today_slate',
                            default => 'today_slate.mlb',
                        },
                        $day,
                    ),
                );
            } catch (\Throwable) {
                // Nothing to do — we're already in the fail-soft path.
            }

            return [];
        }
    }

    /**
     * Fired by the sport tab in slate-filter-bar. Guards the incoming value
     * so a stray tab (or old client) can't push us into an unsupported sport.
     * Resetting analyzingIndex here keeps a drawer from re-opening against
     * a stale index that no longer maps into the new slate.
     */
    public function setSport(string $sport): void
    {
        $s = strtoupper($sport);
        if (! in_array($s, self::SUPPORTED_SPORTS, true)) {
            return;
        }
        if ($this->sport === $s) {
            return;
        }
        $this->sport = $s;
        $this->analyzingIndex = null;
    }

    /**
     * Extract the sort key for a single pick in a sport-agnostic way. The
     * MLB slate carries `hrScore.*`; the NFL slate carries `tdScore.*`. This
     * helper is the ONE place `slate()` / `topPicks()` cross that divide.
     *
     *   score       → HR score  || TD score
     *   recentHr    → last-10 HR || last-3 TD  (dropdown label swaps per sport)
     *   splitOps    → split OPS  || opponent DEF rank (LOW = better matchup;
     *                                                  we invert so DESC still
     *                                                  reads "hardest first")
     *
     * @param  array<string, mixed>  $player
     */
    private function scoreKeyFor(array $player, string $sortBy): ?float
    {
        $hr = is_array($player['hrScore']   ?? null) ? $player['hrScore']   : [];
        $td = is_array($player['tdScore']   ?? null) ? $player['tdScore']   : [];
        $gl = is_array($player['goalScore'] ?? null) ? $player['goalScore'] : [];
        $nb = is_array($player['nbaScore']  ?? null) ? $player['nbaScore']  : [];

        $val = match ($sortBy) {
            'score'    => $hr['score']    ?? $td['score']    ?? $gl['score']       ?? $nb['score'] ?? null,
            // NBA: "recent first baskets" is the semantic parallel to
            // NHL recentGoals; v1 ships without a per-game first-basket
            // mine so this field is always null — the sort key falls
            // through cleanly without crashing.
            'recentHr' => $hr['recentHr'] ?? $td['recentTd'] ?? $gl['recentGoals'] ?? ($player['recent_first_baskets'] ?? null),
            // NBA: usage rate is the strongest sort-friendly volume
            // predictor (parallel to NHL shots-per-game / MLB split-OPS).
            'splitOps' => $hr['splitOps']
                          ?? (isset($td['opponentDefRank']) && is_numeric($td['opponentDefRank'])
                                ? (33 - (int) $td['opponentDefRank'])
                                : null)
                          ?? $gl['shotsPerGame']
                          ?? ($player['usage_rate'] ?? null),
            default    => null,
        };

        return is_numeric($val) ? (float) $val : null;
    }

    /**
     * The slate the view actually renders: rawSlate() with
     * per-game filter (score ≥ $minScore) and per-game sort applied.
     *
     * Filtering and sorting happen at the Livewire layer — never inside
     * TodaySlateService — so the 30-minute HTTP cache is shared across
     * every filter state. See docblock on the class.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function slate(): array
    {
        $min    = max(0, min(100, $this->minScore));
        $sortBy = in_array($this->sortBy, self::SORT_KEYS, true) ? $this->sortBy : 'score';

        $games = $this->rawSlate();
        if ($games === []) {
            return [];
        }

        foreach ($games as $gIdx => $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];

            // Filter: keep picks with score >= $min. Picks that haven't been
            // scored yet (score null) survive only when the slider is at 0 —
            // anything above cuts them out. Reads hrScore.score OR tdScore.score
            // via the sport-agnostic helper.
            if ($min > 0) {
                $players = array_values(array_filter($players, function ($p) use ($min) {
                    if (! is_array($p)) {
                        return false;
                    }
                    $s = $this->scoreKeyFor($p, 'score');
                    return $s !== null && $s >= $min;
                }));
            }

            // Sort DESC by the chosen key, nulls last, alpha tiebreak
            // for determinism.
            usort($players, function ($a, $b) use ($sortBy) {
                $av = is_array($a) ? $this->scoreKeyFor($a, $sortBy) : null;
                $bv = is_array($b) ? $this->scoreKeyFor($b, $sortBy) : null;

                if ($av === null && $bv === null) {
                    return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
                }
                if ($av === null) {
                    return 1;
                }
                if ($bv === null) {
                    return -1;
                }
                $cmp = $bv <=> $av;
                if ($cmp !== 0) {
                    return $cmp;
                }
                return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
            });

            $games[$gIdx]['players'] = $players;
        }

        return $games;
    }

    /**
     * The real date the slate is for. For MLB this is today — baseball
     * runs every day. For NFL the service routes to the next game day
     * when the current day has no games (Thu TNF, Sun afternoon, Mon
     * MNF), so we read the first game's `game_time` to recover what the
     * service actually chose. Falls back to today when the slate is
     * empty or the first game has no parseable time.
     */
    #[Computed]
    public function slateDate(): CarbonImmutable
    {
        $tz = config('app.timezone');
        $slate = $this->slate;
        if (! empty($slate)) {
            // Prefer the full YYYY-MM-DD stored by NflTodaySlateService.
            // Previous code tried to parse `game_time` which is only HH:MM
            // (e.g. "20:15") — Carbon parses that as *today* at 20:15,
            // which always collapsed back to today's date and made the
            // whole day-aware label pass a no-op on Friday-sees-Sunday
            // visits. game_date was added for this exact lookup.
            $firstDate = $slate[0]['game_date'] ?? null;
            if (is_string($firstDate) && $firstDate !== '') {
                try {
                    return CarbonImmutable::parse($firstDate, $tz);
                } catch (\Throwable) {
                    // fall through
                }
            }
            // Fallback — old cached slates without game_date. Pull from
            // the HH:MM `game_time`; still "today" but at least it's
            // not a parse error.
            $firstTime = $slate[0]['game_time'] ?? null;
            if (is_string($firstTime) && $firstTime !== '') {
                try {
                    return CarbonImmutable::parse($firstTime)->setTimezone($tz);
                } catch (\Throwable) {
                    // fall through
                }
            }
        }
        return CarbonImmutable::now($tz);
    }

    /**
     * Human date for the header — reflects the slate's ACTUAL date,
     * not today's calendar date. Fri afternoon with Sunday's NFL games
     * cached now reads "Sun · Oct 4" not "Fri · Oct 2".
     */
    #[Computed]
    public function dateLabel(): string
    {
        return $this->slateDate->translatedFormat('D · M j');
    }

    /**
     * Day-aware eyebrow accent for the header. The old copy was
     * hardcoded "slate." under "Tonight's" which lied every time the
     * NFL service rolled forward to the next game day:
     *   · same-day       → "Tonight's slate" (unchanged)
     *   · Thursday slate → "Thursday slate" (TNF)
     *   · Sunday slate   → "Sunday slate"   (main NFL card)
     *   · Monday slate   → "Monday slate"   (MNF)
     *   · other weekday  → "Friday slate" / "Saturday slate" / etc.
     */
    #[Computed]
    public function slateDayTitle(): string
    {
        $tz = config('app.timezone');
        $todayStr = CarbonImmutable::now($tz)->toDateString();
        $slateStr = $this->slateDate->toDateString();
        if ($todayStr === $slateStr) {
            return "Tonight's";
        }
        return $this->slateDate->translatedFormat('l').'';
    }

    /**
     * Fire a soft-nav to /flags/new with query params so FlagLog::mount can
     * pre-fill the form and trigger its weather + player + matchup fetches.
     *
     * MLB path: `player + team + mlb_id`.
     * NFL path: `player + team + sport=NFL + position + espn_id` — no MLB id
     *           exists so we pass through the ESPN id under its own key and
     *           tag the sport so the flag form knows which stack to load.
     */
    public function flagPlayer(
        string $playerName,
        string $team,
        ?int $mlbId = null,
        ?string $sport = null,
        ?string $position = null,
        ?int $espnId = null,
        ?int $nhlId = null,
        ?int $nbaId = null,
    ): void {
        $params = [
            'player' => $playerName,
            'team'   => $team,
        ];
        if ($mlbId !== null && $mlbId > 0) {
            $params['mlb_id'] = $mlbId;
        }
        if ($sport !== null && $sport !== '') {
            $params['sport'] = strtoupper($sport);
        }
        if ($position !== null && $position !== '') {
            $params['position'] = $position;
        }
        if ($espnId !== null && $espnId > 0) {
            $params['espn_id'] = $espnId;
        }
        if ($nhlId !== null && $nhlId > 0) {
            $params['nhl_id'] = $nhlId;
        }
        if ($nbaId !== null && $nbaId > 0) {
            $params['nba_id'] = $nbaId;
        }

        $this->redirectRoute('flags.new', $params, navigate: true);
    }

    /**
     * Open the analysis drawer for the pick at the given flat slate index.
     * Called by `<x-hr-pick-card>` whose Analysis button fires
     * `wire:click="analyze({{ (int) $itemIndex }})"` with a single integer
     * argument. today.blade.php feeds a running counter into each card so
     * the flat index maps one-to-one onto the sorted+filtered slate.
     *
     * @param  int  $itemIndex  Flat index across the whole slate. Out-of-range
     *                          values are ignored so a stale click after a
     *                          filter change can't open a phantom drawer.
     */
    public function analyze(int $itemIndex): void
    {
        if ($itemIndex < 0) {
            return;
        }
        $this->analyzingIndex = $itemIndex;
    }

    /**
     * Close the analysis drawer. Wired to the drawer's close button and to
     * the backdrop `wire:click.self` handler. Also fires on ESC via the
     * drawer's own keydown handler.
     */
    public function closeAnalysis(): void
    {
        $this->analyzingIndex = null;
    }

    /**
     * Toggle the Watchlist star on the pick at (gameIdx, playerIdx) in the
     * current (post-filter, post-sort) slate. Resolves the pick from the
     * same `slate` array the view renders so the pointer always matches
     * what the user is clicking on, then hands off to WatchlistService
     * which does the add-or-remove.
     *
     * Clearing the `watchedKeys` computed below the call ensures the
     * star glyph on EVERY card re-renders with its new filled / outline
     * state on the next Livewire render — the set the view diffs against
     * is rebuilt from the fresh DB rows.
     */
    public function toggleWatch(int $gameIdx, int $playerIdx): void
    {
        $user = auth()->user();
        if ($user === null) {
            return;
        }

        $slate = $this->slate;
        $game  = $slate[$gameIdx] ?? null;
        if (! is_array($game)) {
            return;
        }
        // When the view uses playersForCurrentMarket (NFL market tab)
        // the on-page index is the post-filter index. Re-apply the
        // same transform so the index aligns with what the user saw.
        $players = $this->playersForCurrentMarket(
            is_array($game['players'] ?? null) ? $game['players'] : []
        );
        $pick = $players[$playerIdx] ?? null;
        if (! is_array($pick) || ! isset($pick['name']) || $pick['name'] === '') {
            return;
        }

        app(WatchlistService::class)->toggle($user, $pick, $this->sport);

        // Invalidate the computed so the star glyphs re-render.
        unset($this->watchedKeys, $this->mySlip);

        // Soft signal for anything else on the page listening for a
        // watchlist change (e.g. a future "N on watch" badge).
        $this->dispatch('watchlist-updated');
    }

    /**
     * Set of "SPORT|player_name" strings currently on the user's
     * today-watchlist. The pick card's star-icon reads this via
     * in_array() to decide filled vs outline. Lives behind a #[Computed]
     * so it's hit once per render, not once per card.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function watchedKeys(): array
    {
        $user = auth()->user();
        if ($user === null) {
            return [];
        }
        return app(WatchlistService::class)
            ->entriesForToday($user)
            ->map(fn ($e) => strtoupper((string) $e->sport) . '|' . (string) $e->player_name)
            ->values()
            ->all();
    }

    /**
     * The N highest-scored picks across the ENTIRE slate — cross-game
     * leaderboard for the "Tonight's Top Flags" section at the top of
     * /today. Each pick carries a `_flatIndex` matching its position in
     * the game-grouped view below, so the ANALYSIS button on a top-pick
     * card opens the same drawer as its game-view twin. `_rank` is 1-N
     * for the medal / rank badge. `_game` carries the enclosing game
     * context so <x-hr-pick-card> can render the vs-pitcher / park line
     * without a second lookup.
     *
     * Reads `slate` (post-filter, post-sort) so the leaderboard respects
     * the min-score slider — bump the slider to 70 and the leaderboard
     * only shows picks scoring ≥70.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function topPicks(): array
    {
        // Top 8 across the whole slate — the 3-medal podium (gold / silver /
        // bronze) plus a further 5 "featured" ranks (diamond → rose). See
        // today.blade.php for the per-rank rail styling.
        $limit = 8;
        $flat  = 0;
        $all   = [];

        foreach ($this->slate as $gameIdx => $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            // Build a parallel post-filter list so top-picks cards can
            // call toggleWatch(gameIdx, filteredPlayerIdx) and have the
            // SERVER resolve the same pick the user clicked on. This
            // matches what today.blade.php renders in the game-grouped
            // section below.
            $filtered = $this->playersForCurrentMarket($players);
            $filteredIdxByName = [];
            foreach ($filtered as $fi => $fp) {
                if (is_array($fp) && isset($fp['name'])) {
                    $filteredIdxByName[(string) $fp['name']] = $fi;
                }
            }

            foreach ($players as $player) {
                if (! is_array($player)) {
                    $flat++;
                    continue;
                }
                // Prop-market filter (NFL only) — for RUSH_YDS keep only
                // rushers, for REC_YDS keep only pass-catchers. ANY_TD
                // keeps everyone. MLB path is untouched.
                if ($this->sport === 'NFL' && ! $this->matchesNflMarket($player)) {
                    $flat++;
                    continue;
                }
                $player['_flatIndex']       = $flat;
                $player['_game']            = $game;
                $player['_gameIndex']       = $gameIdx;
                // Index into the SAME post-filter list the game-grouped
                // render uses, so toggleWatch resolves the exact pick.
                $player['_watchPlayerIndex'] = $filteredIdxByName[(string) ($player['name'] ?? '')] ?? null;
                $all[]                      = $player;
                $flat++;
            }
        }

        // Cross-game sort by composite score DESC. NFL prop-market tabs
        // switch the sort key: ANY_TD uses tdScore, RUSH_YDS re-weights
        // toward goal-line carries + team implied points, REC_YDS toward
        // red-zone targets + implied points. MLB always uses hrScore.
        usort($all, function ($a, $b) {
            $as = $this->marketAdjustedScore(is_array($a) ? $a : []) ?? -1.0;
            $bs = $this->marketAdjustedScore(is_array($b) ? $b : []) ?? -1.0;
            $cmp = $bs <=> $as;
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        // Dedupe by player id BEFORE slicing. A doubleheader (MLB) or a
        // reschedule the schedule feed still lists twice would otherwise
        // put the same batter on the podium twice — e.g. Ben Rice in both
        // halves of a NYY twin bill. `mlb_id` handles MLB; `espn_id`
        // handles NFL. We keep the first (highest-scored) occurrence
        // because usort() above already sorted by score DESC, so the
        // first hit is the game with the tougher matchup edge.
        $seen  = [];
        $dedup = [];
        foreach ($all as $p) {
            $id = (int) ($p['mlb_id'] ?? $p['espn_id'] ?? $p['nhl_id'] ?? $p['nba_id'] ?? 0);
            if ($id > 0) {
                if (isset($seen[$id])) {
                    continue;
                }
                $seen[$id] = true;
            }
            $dedup[] = $p;
        }
        $all = array_slice($dedup, 0, $limit);

        foreach ($all as $i => &$p) {
            $p['_rank'] = $i + 1;
        }
        unset($p);

        return $all;
    }

    /**
     * Lock / Chalk / Dark Horse rows stamped by PickInsightService, in that
     * order, each with the flat index the analysis drawer expects.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function slateLabels(): array
    {
        if (! in_array($this->sport, ['NFL', 'NHL'], true)) {
            return [];
        }

        $found = [];
        $flat = 0;
        foreach ($this->slate as $game) {
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $player) {
                $label = is_array($player) ? ($player['insight']['label'] ?? null) : null;
                if (is_string($label) && ! isset($found[$label])) {
                    $found[$label] = $player + ['_flatIndex' => $flat, '_game' => $game];
                }
                $flat++;
            }
        }

        return array_values(array_filter([
            $found['LOCK'] ?? null,
            $found['CHALK'] ?? null,
            $found['DARK HORSE'] ?? null,
        ]));
    }

    /**
     * Every game on the slate, each with its best and runner-up leg,
     * ranked by the strength of the best leg. This is the whole-slate pool
     * the ready-made parlays are drawn from. Games already under way stay
     * in the pool and are flagged with `started` so the view can label them.
     *
     * @return array{games: array<int, array{best: array<string, mixed>, alt: array<string, mixed>|null, started: bool}>, started: int}
     */
    #[Computed]
    public function parlayPool(): array
    {
        if (! $this->parlayReady()) {
            return ['games' => [], 'started' => 0];
        }

        $slate   = $this->slate;
        $now     = CarbonImmutable::now(config('app.timezone'));
        $games   = [];
        $started = 0;
        foreach ($this->parlayRows() as $gi => $rows) {
            $isStarted = $this->gameStarted($slate[$gi] ?? [], $now);
            usort($rows, static fn ($a, $b) => $b['_value'] <=> $a['_value']);
            if ($rows !== []) {
                $started += $isStarted ? 1 : 0;
                $games[] = ['best' => $rows[0], 'alt' => $rows[1] ?? null, 'started' => $isStarted];
            }
        }
        usort($games, static fn ($a, $b) => $b['best']['_value'] <=> $a['best']['_value']);

        return ['games' => $games, 'started' => $started];
    }

    /** True once a game's puck drop / kickoff is in the past. */
    private function gameStarted(array $game, CarbonImmutable $now): bool
    {
        $time = (string) ($game['game_time'] ?? '');
        $date = (string) ($game['game_date'] ?? '');
        if ($time === '' || $date === '') {
            return false;
        }
        try {
            return CarbonImmutable::parse("{$date} {$time}", config('app.timezone'))->lte($now);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Ready-made one-leg-per-game parlays: the games whose best leg is
     * strongest, one player each, at 3 and 4 legs. Each leg carries the
     * game's runner-up as a swap. Legs from different games are close to
     * independent, so the combined chance is the plain product.
     *
     * @return array<int, array{games: array<int, array<string, mixed>>, prob: float, fair: string}>
     */
    #[Computed]
    public function gameParlays(): array
    {
        $games = $this->parlayPool['games'];

        $out = [];
        foreach ([3, 4] as $n) {
            if (count($games) < $n) {
                continue;
            }
            $pick = array_slice($games, 0, $n);
            $prob = array_product(array_map(static fn ($g) => (float) $g['best']['insight']['prob'], $pick));
            $out[$n] = ['games' => $pick, 'prob' => $prob, 'fair' => MoneylineMath::probabilityToAmericanOdds(max(0.001, $prob))];
        }
        return $out;
    }

    /**
     * The user's own parlay: every starred pick on tonight's slate, with
     * the combined chance and a flag when two legs share a game.
     *
     * @return array{legs: array<int, array<string, mixed>>, prob: float, fair: string, same_game: bool}|null
     */
    #[Computed]
    public function mySlip(): ?array
    {
        if (! $this->parlayReady()) {
            return null;
        }
        $keys = array_flip($this->watchedKeys);
        $legs = [];
        foreach ($this->parlayRows() as $rows) {
            foreach ($rows as $r) {
                if (isset($keys[$this->sport.'|'.(string) ($r['name'] ?? '')])) {
                    $legs[] = $r;
                }
            }
        }
        if ($legs === []) {
            return ['legs' => [], 'prob' => 0.0, 'fair' => '', 'same_game' => false];
        }
        $prob = array_product(array_map(static fn ($r) => (float) $r['insight']['prob'], $legs));
        return [
            'legs'      => $legs,
            'prob'      => $prob,
            'fair'      => MoneylineMath::probabilityToAmericanOdds(max(0.001, min(0.999, $prob))),
            'same_game' => count(array_unique(array_column($legs, '_gameIndex'))) < count($legs),
        ];
    }

    private function parlayReady(): bool
    {
        return in_array($this->sport, ['NFL', 'NHL'], true)
            && ($this->sport !== 'NFL' || $this->nflMarket === 'ANY_TD');
    }

    /**
     * Slate players with an insight, grouped by game, carrying the indexes
     * the drawer (flat) and the watch star (game, player) resolve against.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    private function parlayRows(): array
    {
        $out = [];
        $flat = 0;
        foreach ($this->slate as $gi => $game) {
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $pi => $p) {
                if (is_array($p) && is_array($p['insight'] ?? null)) {
                    $out[$gi][] = $p + [
                        '_flatIndex'   => $flat,
                        '_gameIndex'   => $gi,
                        '_playerIndex' => $pi,
                        '_matchup'     => ($game['away_team'] ?? '').' @ '.($game['home_team'] ?? ''),
                        '_value'       => PickInsightService::legValue($p),
                    ];
                }
                $flat++;
            }
        }
        return $out;
    }

    /**
     * Graded hit rate by tier over the last 90 days, for the banner above
     * the leaderboard.
     *
     * @return array<string, array{hits:int, samples:int, rate:float}>
     */
    #[Computed]
    public function modelRecord(): array
    {
        if (! in_array($this->sport, ['NFL', 'NHL'], true)) {
            return [];
        }
        return app(\App\Services\Picks\PickInsightService::class)->tierRecord(strtolower($this->sport));
    }

    /**
     * The pick currently in the analysis drawer, or null when the drawer
     * is closed / the stored index is out of range. Returns the pick's own
     * payload with a `_game` sub-array attached carrying the enclosing
     * game context (opposing starter, weather, park, pitch arsenal) so
     * the drawer can render every section without a second lookup.
     *
     * @return array<string, mixed>|null
     */
    #[Computed]
    public function analyzingItem(): ?array
    {
        if ($this->analyzingIndex === null) {
            return null;
        }

        $flat = 0;
        foreach ($this->slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $player) {
                if ($flat === $this->analyzingIndex) {
                    if (! is_array($player)) {
                        return null;
                    }
                    // `_game` is a private sub-key (underscore prefix) so
                    // it never collides with a pick field.
                    $player['_game'] = $game;
                    return $player;
                }
                $flat++;
            }
        }

        return null;
    }

    /**
     * NFL same-game stack candidates — QB + top WR/TE from the same
     * team, ranked by combined TdScore. Books price prop legs
     * independently; same-team passing stacks have real positive
     * correlation that leaves EV on the table.
     *
     * MLB-only slate → empty. NHL-only slate → empty.
     * Returns at most 5 stacks per request.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function correlatedStacks(): array
    {
        $svc = app(CorrelationService::class);
        return match ($this->sport) {
            'NFL'   => $svc->nflSameGameStacks($this->slate, limit: 5),
            'MLB'   => $svc->mlbSameTeamStacks($this->slate, limit: 5),
            default => [],
        };
    }

    /**
     * Section-header + card labels for the stacks block. Varies per
     * sport so the UI reads honestly about what kind of pair you're
     * looking at.
     *
     * @return array{title:string,subtitle:string,body:string,leg_a:string,leg_b:string}
     */
    #[Computed]
    public function stacksCopy(): array
    {
        return match ($this->sport) {
            'MLB' => [
                'title'    => 'High-implied stacks',
                'subtitle' => 'Same-team top HR pairs',
                'body'     => "In high-implied games, teammates feast together. Books price HR props independently — if one hitter crushes, the pitcher's done and the park is right.",
                'leg_a'    => '1B',
                'leg_b'    => '2B',
            ],
            default => [
                'title'    => 'Game Stacks',
                'subtitle' => 'Same-team passing correlations',
                'body'     => "Books price prop legs independently. A QB throwing TDs usually hits his top receiver on the same drive — stack both for positive EV.",
                'leg_a'    => 'QB',
                'leg_b'    => '', // falls through to position code
            ],
        };
    }

    public function render()
    {
        return view('livewire.today');
    }
}
