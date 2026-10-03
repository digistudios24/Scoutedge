<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Dtos\EdgeRow;
use App\Services\Edge\EdgeComputationService;
use App\Services\LineShoppingService;
use App\Services\NbaTodaySlate\NbaTodaySlateService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * EdgeBoard — the owner-only "rank every pick by market edge" surface.
 *
 * /today sorts by composite model score. That tells you which player we
 * like MOST — but a 70-score player at a fair +200 is often a worse bet
 * than a 55-score player at an inflated +500, because the second one has
 * more edge over the price. /edges answers that second question.
 *
 * Data flow:
 *   1. Pull each sport's slate from its existing TodaySlate* service — the
 *      same cached data /today already rides, no new HTTP.
 *   2. For every player, derive a model probability from its sport-specific
 *      score via MoneylineMath. Pull the "best book price" via
 *      LineShoppingService::bestPriceFor() — null today for every call
 *      (no odds-feed integration yet; see that method's docblock), which
 *      the view renders as "No line".
 *   3. EdgeComputationService folds the two into an EdgeRow — model prob,
 *      implied prob, edge in percentage points, fair American, quarter-Kelly.
 *   4. Sort DESC by edge (nulls last), filter on the chip row, render.
 *
 * No sport slate ever triggers a 500 on this page — every pull is caught
 * and collapsed to an empty contribution so the Edge Board renders even
 * when one of the four slate services is unhappy. Same guardrail /today
 * already uses.
 */
#[Layout('layouts.owner-desktop')]
#[Title("Edge Board · ScoutEdge")]
class EdgeBoard extends Component
{
    /**
     * Sport filter chip. 'all' is the default; the per-sport chips narrow
     * the list to one league. `#[Url]` so the state survives soft nav and
     * refresh — the owner can share a /edges?sport=NFL link.
     */
    #[Url(as: 'sport', except: 'all')]
    public string $sportFilter = 'all';

    /**
     * Edge filter chip. 'all' shows every row, 'positive' only +edge rows,
     * 'big' only ≥3pp, 'mispriced' only ≥5pp. The default stays 'all' so
     * a fresh page load shows the whole slate — the owner can narrow.
     */
    #[Url(as: 'edge', except: 'all')]
    public string $edgeFilter = 'all';

    /**
     * Hide rows that have no book price resolved. Default ON — without a
     * price the whole point of the board collapses to "same list as /today",
     * so the user has to opt-IN to see them.
     */
    #[Url(as: 'noline', except: true)]
    public bool $hideNoLine = true;

    private const SUPPORTED_SPORT_FILTERS = ['all', 'MLB', 'NFL', 'NHL', 'NBA'];

    private const SUPPORTED_EDGE_FILTERS  = ['all', 'positive', 'big', 'mispriced'];

    /** Big-edge threshold (in percentage points) for the ≥3pp chip. */
    private const BIG_EDGE_PP = 3.0;

    /** Market-mispricing threshold (in percentage points) for the ≥5pp chip. */
    private const MISPRICING_PP = 5.0;

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    public function setSportFilter(string $sport): void
    {
        $s = $sport === 'all' ? 'all' : strtoupper(trim($sport));
        if (! in_array($s, self::SUPPORTED_SPORT_FILTERS, true)) {
            return;
        }
        $this->sportFilter = $s;
    }

    public function setEdgeFilter(string $edge): void
    {
        $e = strtolower(trim($edge));
        if (! in_array($e, self::SUPPORTED_EDGE_FILTERS, true)) {
            return;
        }
        $this->edgeFilter = $e;
    }

    public function toggleHideNoLine(): void
    {
        $this->hideNoLine = ! $this->hideNoLine;
    }

    /**
     * Flatten every pick across the four sport slates into a single list
     * of EdgeRows, sorted by edge DESC (nulls last). The sort key is edge
     * percentage points; ties break on model probability so two rows with
     * no book price are at least ordered by model confidence.
     *
     * Every slate pull is fail-soft — one blown service drops its sport's
     * contribution to zero rather than taking down the whole page. Same
     * guardrail /today uses on its rawSlate() computed.
     *
     * @return array<int, EdgeRow>
     */
    #[Computed]
    public function rows(): array
    {
        // Cache the heavy fan-out (266 picks × 4 slate fetches × fuzzy
        // odds-match per row) for 60 seconds per user. Filter-chip clicks
        // trigger a new Livewire request and would otherwise recompute from
        // scratch every time; this collapses the hot path to a single
        // Cache::get on every click after the first.
        $cacheKey = \App\Support\CacheSchema::key(
            'edge.rows',
            (int) auth()->id(),
            now(config('app.timezone'))->format('YmdHi'),
        );

        $rows = \Illuminate\Support\Facades\Cache::remember(
            $cacheKey,
            now()->addSeconds(60),
            fn () => $this->buildRows(),
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * The slow path — walks every sport slate + odds resolver. Only runs
     * through rows() behind a 60-second cache. Separated so a cache-busting
     * operation (future "refresh odds now" button) can call it directly.
     *
     * @return array<int, EdgeRow>
     */
    private function buildRows(): array
    {
        $service  = app(EdgeComputationService::class);
        $lineShop = app(LineShoppingService::class);

        $all = [];
        foreach ($this->allSlates() as $sport => $slate) {
            foreach ($slate as $game) {
                $players = is_array($game['players'] ?? null) ? $game['players'] : [];
                foreach ($players as $player) {
                    if (! is_array($player)) {
                        continue;
                    }
                    $name = (string) ($player['name'] ?? '');
                    $team = (string) ($player['team'] ?? '');
                    if ($name === '') {
                        continue;
                    }

                    try {
                        $market = $this->marketLabelFor($sport);
                        $book = $lineShop->bestPriceFor($sport, $market, $name, $team);
                    } catch (Throwable $e) {
                        Log::warning('EdgeBoard::buildRows bestPriceFor fail-soft', [
                            'sport'  => $sport,
                            'player' => $name,
                            'ex'     => $e::class,
                            'msg'    => $e->getMessage(),
                        ]);
                        $book = null;
                    }

                    try {
                        $all[] = $service->compute($sport, $player, $book);
                    } catch (Throwable $e) {
                        Log::warning('EdgeBoard::buildRows compute fail-soft', [
                            'sport'  => $sport,
                            'player' => $name,
                            'ex'     => $e::class,
                            'msg'    => $e->getMessage(),
                        ]);
                    }
                }
            }
        }

        usort($all, function (EdgeRow $a, EdgeRow $b): int {
            $av = $a->edge_percentage_points;
            $bv = $b->edge_percentage_points;
            if ($av === null && $bv === null) {
                return $b->model_probability <=> $a->model_probability;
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
            return $b->model_probability <=> $a->model_probability;
        });

        return $all;
    }

    /**
     * The rows actually rendered, after the sport / edge / no-line chips
     * are applied. Separated from rows() so the counts shown on each chip
     * reflect the full computed list, not the post-filter one.
     *
     * @return array<int, EdgeRow>
     */
    #[Computed]
    public function filteredRows(): array
    {
        $rows = $this->rows;

        if ($this->hideNoLine) {
            $rows = array_values(array_filter($rows, fn (EdgeRow $r) => $r->hasBookLine()));
        }

        if ($this->sportFilter !== 'all') {
            $target = $this->sportFilter;
            $rows = array_values(array_filter($rows, fn (EdgeRow $r) => $r->sport === $target));
        }

        if ($this->edgeFilter !== 'all') {
            $rows = array_values(array_filter($rows, function (EdgeRow $r): bool {
                $e = $r->edge_percentage_points;
                if ($e === null) {
                    return false;
                }
                return match ($this->edgeFilter) {
                    'positive'  => $e > 0.0,
                    'big'       => $e >= self::BIG_EDGE_PP,
                    'mispriced' => $e >= self::MISPRICING_PP,
                    default     => true,
                };
            }));
        }

        return $rows;
    }

    /**
     * Chip-count summary. Reads the UNFILTERED row list so each count tells
     * the owner how many picks WOULD show if they clicked that chip —
     * matching the Matchups board's pattern.
     *
     * @return array{total:int, with_line:int, no_line:int, mlb:int, nfl:int, nhl:int, nba:int, positive:int, big:int, mispriced:int}
     */
    #[Computed]
    public function summary(): array
    {
        $counts = [
            'total' => 0, 'with_line' => 0, 'no_line' => 0,
            'mlb' => 0, 'nfl' => 0, 'nhl' => 0, 'nba' => 0,
            'positive' => 0, 'big' => 0, 'mispriced' => 0,
        ];
        foreach ($this->rows as $r) {
            $counts['total']++;
            if ($r->hasBookLine()) {
                $counts['with_line']++;
            } else {
                $counts['no_line']++;
            }
            $sportKey = strtolower($r->sport);
            if (isset($counts[$sportKey])) {
                $counts[$sportKey]++;
            }
            $e = $r->edge_percentage_points;
            if ($e !== null) {
                if ($e > 0.0) {
                    $counts['positive']++;
                }
                if ($e >= self::BIG_EDGE_PP) {
                    $counts['big']++;
                }
                if ($e >= self::MISPRICING_PP) {
                    $counts['mispriced']++;
                }
            }
        }
        return $counts;
    }

    public function render(): View
    {
        return view('livewire.edges-board');
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * Pull every sport's slate at once, fail-soft per sport. Returns a map
     * sport → slate array; a failed sport maps to an empty array.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function allSlates(): array
    {
        return [
            'MLB' => $this->safeSlate(fn () => app(TodaySlateService::class)->slateFor(), 'MLB'),
            'NFL' => $this->safeSlate(fn () => app(NflTodaySlateService::class)->slateFor(), 'NFL'),
            'NHL' => $this->safeSlate(fn () => app(NhlTodaySlateService::class)->slateFor(), 'NHL'),
            'NBA' => (bool) config('scoutedge.features.nba_slate', true)
                ? $this->safeSlate(fn () => app(NbaTodaySlateService::class)->slateFor(), 'NBA')
                : [],
        ];
    }

    /**
     * Run a slate thunk inside a try/catch. One blown slate collapses to an
     * empty list rather than failing the whole page — the Edge Board stays
     * useful even when one of the four services is unhappy.
     *
     * @param  callable():array<int, array<string, mixed>>  $thunk
     * @return array<int, array<string, mixed>>
     */
    private function safeSlate(callable $thunk, string $sport): array
    {
        try {
            $result = $thunk();
            return is_array($result) ? $result : [];
        } catch (Throwable $e) {
            Log::warning('EdgeBoard::safeSlate fail-soft', [
                'sport' => $sport,
                'ex'    => $e::class,
                'msg'   => $e->getMessage(),
            ]);
            return [];
        }
    }

    /** Market label handed to LineShoppingService — same one EdgeRow renders. */
    private function marketLabelFor(string $sport): string
    {
        return match ($sport) {
            'MLB' => 'Anytime HR',
            'NFL' => 'Anytime TD',
            'NHL' => 'Anytime Goal',
            'NBA' => 'First Basket',
            default => 'Prop',
        };
    }
}
