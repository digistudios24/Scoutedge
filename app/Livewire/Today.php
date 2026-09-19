<?php

namespace App\Livewire;

use App\Services\TodaySlate\TodaySlateService;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Computed;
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
#[Layout('layouts.app')]
#[Title("Today's slate · ScoutEdge")]
class Today extends Component
{
    /** Sport toggle. MLB is the only value the component acts on today. */
    public string $sport = 'MLB';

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
    }

    /**
     * Return the raw slate straight from TodaySlateService with no filter
     * or sort applied. Kept separate so `slate()` can layer on the view
     * state without hitting the service twice.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function rawSlate(): array
    {
        if ($this->sport !== 'MLB') {
            return [];
        }
        return app(TodaySlateService::class)->slateFor();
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

            // Filter: keep picks with hrScore.score >= $min. Picks that
            // haven't been scored by Agent 1 yet (score null) survive
            // only when the slider is at 0 — anything above cuts them out.
            if ($min > 0) {
                $players = array_values(array_filter($players, function ($p) use ($min) {
                    $s = $p['hrScore']['score'] ?? null;
                    return is_numeric($s) && (int) $s >= $min;
                }));
            }

            // Sort DESC by the chosen key, nulls last, alpha tiebreak
            // for determinism.
            usort($players, function ($a, $b) use ($sortBy) {
                $av = $a['hrScore'][$sortBy] ?? null;
                $bv = $b['hrScore'][$sortBy] ?? null;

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
     * Human date for the header. Uses APP_TIMEZONE so the label matches the
     * schedule the service actually asked for.
     */
    #[Computed]
    public function dateLabel(): string
    {
        return CarbonImmutable::now(config('app.timezone'))
            ->translatedFormat('D · M j');
    }

    /**
     * Fire a soft-nav to /flags/new with query params so FlagLog::mount can
     * pre-fill the form and trigger its weather + player + matchup fetches.
     */
    public function flagPlayer(string $playerName, string $team, ?int $mlbId = null): void
    {
        $params = [
            'player' => $playerName,
            'team'   => $team,
        ];
        if ($mlbId !== null && $mlbId > 0) {
            $params['mlb_id'] = $mlbId;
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
        $limit = 10;
        $flat  = 0;
        $all   = [];

        foreach ($this->slate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            foreach ($players as $player) {
                if (! is_array($player)) {
                    $flat++;
                    continue;
                }
                $player['_flatIndex'] = $flat;
                $player['_game']      = $game;
                $all[]                = $player;
                $flat++;
            }
        }

        // Cross-game sort by HR score DESC. Picks without a score sink.
        usort($all, function ($a, $b) {
            $as = $a['hrScore']['score'] ?? -1;
            $bs = $b['hrScore']['score'] ?? -1;
            $cmp = $bs <=> $as;
            if ($cmp !== 0) {
                return $cmp;
            }
            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        $all = array_slice($all, 0, $limit);

        foreach ($all as $i => &$p) {
            $p['_rank'] = $i + 1;
        }
        unset($p);

        return $all;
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

    public function render()
    {
        return view('livewire.today');
    }
}
