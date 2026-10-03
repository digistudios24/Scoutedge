<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\Nfl\NflDefenseEpaService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Throwable;

/**
 * MatchupsBoard — owner-only weekly NFL matchup board.
 *
 * One card per NFL game kicking off in the next 7 days, with each team's
 * offense scored against the OTHER team's defense per position (QB / RB /
 * WR / TE), using the EPA/play difficulty tags NflDefenseEpaService already
 * produces for /today's drawer. Zero new HTTP: schedule rides the ESPN
 * scoreboard calls `NflTodaySlateService::scheduleFor()` makes, and defense
 * EPA rides the existing fetchMany() pool (one HTTP call per phase on cold
 * cache, instant on warm).
 *
 * Owner-gated in defense-in-depth with the route middleware. Fail-soft
 * everywhere: an upstream throw collapses to an empty state rather than a
 * 500. Missing EPA data for a cell renders as "—".
 */
#[Layout('layouts.owner-desktop')]
#[Title("Weekly Matchups · ScoutEdge")]
class MatchupsBoard extends Component
{
    /**
     * Filter chip at the top of the page.
     *
     *   · all      — every game (default)
     *   · easy     — only games with at least one EASY defense cell
     *   · brutal   — only games with at least one BRUTAL defense cell
     *   · weekend  — only games kicking off Saturday / Sunday in the window
     *
     * `#[Url]` so the chip state survives soft nav / refresh.
     */
    #[Url(as: 'filter', except: 'all')]
    public string $filter = 'all';

    /** Positions rendered as the 4 rows inside each team column, in order. */
    private const POSITIONS = ['QB', 'RB', 'WR', 'TE'];

    /** Supported filter chip values; anything else collapses to 'all'. */
    private const SUPPORTED_FILTERS = ['all', 'easy', 'brutal', 'weekend'];

    /** Days of the look-ahead window (inclusive). */
    private const WINDOW_DAYS = 7;

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    public function setFilter(string $filter): void
    {
        $f = strtolower(trim($filter));
        if (! in_array($f, self::SUPPORTED_FILTERS, true)) {
            return;
        }
        $this->filter = $f;
    }

    /**
     * The 7-day inclusive window the board scans, in app TZ.
     *
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    #[Computed]
    public function windowRange(): array
    {
        $start = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $end   = $start->addDays(self::WINDOW_DAYS - 1);
        return [$start, $end];
    }

    /**
     * Human date range for the header subtitle (e.g. "Oct 3 – Oct 9").
     */
    #[Computed]
    public function windowLabel(): string
    {
        [$start, $end] = $this->windowRange;
        return $start->format('M j').' – '.$end->format('M j');
    }

    /**
     * Full game list for the window, each annotated with the two per-team
     * defense maps (home_def / away_def), is_today flag, and kickoff label.
     * Sort: today's games first, then chronological. Filter chip applied
     * last so an EASY-only chip count matches what the user sees rendered.
     *
     * @return array<int, array<string, mixed>>
     */
    #[Computed]
    public function games(): array
    {
        [$start, $end] = $this->windowRange;

        try {
            $schedule = app(NflTodaySlateService::class)->scheduleFor($start, $end);
        } catch (Throwable $e) {
            Log::warning('MatchupsBoard::games schedule fail-soft', [
                'ex'  => $e::class,
                'msg' => $e->getMessage(),
            ]);
            $schedule = [];
        }

        if ($schedule === []) {
            return [];
        }

        // Build the per-game (opposing_team, position) pair list once so the
        // EPA pool warms every phase in a single pass. The pool chunk is 12
        // inside NflDefenseEpaService — a 7-day NFL window at most 16 games
        // (32 teams × 4 positions = 128 pairs) still only costs 2 HTTP calls
        // on cold cache (one per phase).
        $pairs = [];
        foreach ($schedule as $g) {
            foreach (self::POSITIONS as $pos) {
                $pairs[] = ['team' => (string) $g['home_team'], 'position' => $pos];
                $pairs[] = ['team' => (string) $g['away_team'], 'position' => $pos];
            }
        }

        $epa = [];
        try {
            $epa = app(NflDefenseEpaService::class)->fetchMany($pairs);
        } catch (Throwable $e) {
            Log::warning('MatchupsBoard::games defense-epa fail-soft', [
                'ex'  => $e::class,
                'msg' => $e->getMessage(),
            ]);
        }

        $todayStr = CarbonImmutable::now(config('app.timezone'))->toDateString();

        $out = [];
        foreach ($schedule as $g) {
            $home = (string) $g['home_team'];
            $away = (string) $g['away_team'];

            // AWAY offense column — the opposing D is HOME, so each row's
            // tag comes from epa["{HOME}.{POS}"]. HOME offense column flips
            // it. Keyed by position so the blade reads directly.
            $awayOffensePanel = []; // POS => dto|null (vs HOME defense)
            $homeOffensePanel = []; // POS => dto|null (vs AWAY defense)
            foreach (self::POSITIONS as $pos) {
                $awayOffensePanel[$pos] = $epa[$home.'.'.$pos] ?? null;
                $homeOffensePanel[$pos] = $epa[$away.'.'.$pos] ?? null;
            }

            $gameDate = (string) ($g['game_date'] ?? '');
            $isToday  = $gameDate !== '' && $gameDate === $todayStr;

            $out[] = [
                'game_id'            => (int) $g['game_id'],
                'game_time'          => (string) $g['game_time'],
                'game_date'          => $gameDate,
                'venue'              => (string) ($g['venue'] ?? ''),
                'home_team'          => $home,
                'away_team'          => $away,
                'is_today'           => $isToday,
                'kickoff_label'      => $this->kickoffLabelFor($gameDate, (string) $g['game_time']),
                'away_offense_panel' => $awayOffensePanel,
                'home_offense_panel' => $homeOffensePanel,
            ];
        }

        // Today-first, then chronological by date + kickoff.
        usort($out, function (array $a, array $b): int {
            if ($a['is_today'] !== $b['is_today']) {
                return $a['is_today'] ? -1 : 1;
            }
            $akey = ($a['game_date'] ?: '9999-99-99').' '.($a['game_time'] ?: '99:99');
            $bkey = ($b['game_date'] ?: '9999-99-99').' '.($b['game_time'] ?: '99:99');
            return strcmp($akey, $bkey);
        });

        return $this->applyFilter($out);
    }

    /**
     * Count summary used by the header + chip badges. Kept computed so the
     * blade reads it once per render.
     *
     * @return array{total:int, today:int, easy:int, brutal:int, weekend:int}
     */
    #[Computed]
    public function summary(): array
    {
        $games = $this->games;
        $totals = ['total' => count($games), 'today' => 0, 'easy' => 0, 'brutal' => 0, 'weekend' => 0];
        foreach ($games as $g) {
            if ($g['is_today']) {
                $totals['today']++;
            }
            if ($this->matchesWeekend($g)) {
                $totals['weekend']++;
            }
            if ($this->gameHasTag($g, 'EASY')) {
                $totals['easy']++;
            }
            if ($this->gameHasTag($g, 'BRUTAL')) {
                $totals['brutal']++;
            }
        }
        return $totals;
    }

    /**
     * Owner clicked a position row. If the game kicks off today, bounce
     * them to /today?sport=NFL so they can open that game's drawer. If the
     * game is later this week, silently no-op — the drawer only exists for
     * today's slate.
     */
    public function openTodayFor(int $gameId): void
    {
        foreach ($this->games as $g) {
            if ((int) $g['game_id'] !== $gameId) {
                continue;
            }
            if (! $g['is_today']) {
                return;
            }
            $this->redirectRoute('today', ['sport' => 'NFL'], navigate: true);
            return;
        }
    }

    public function render(): View
    {
        return view('livewire.matchups-board');
    }

    // --------------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------------

    /**
     * Apply the current filter chip to the sorted game list.
     *
     * @param  array<int, array<string, mixed>>  $games
     * @return array<int, array<string, mixed>>
     */
    private function applyFilter(array $games): array
    {
        return match ($this->filter) {
            'easy'    => array_values(array_filter($games, fn ($g) => $this->gameHasTag($g, 'EASY'))),
            'brutal'  => array_values(array_filter($games, fn ($g) => $this->gameHasTag($g, 'BRUTAL'))),
            'weekend' => array_values(array_filter($games, fn ($g) => $this->matchesWeekend($g))),
            default   => $games,
        };
    }

    /**
     * True when any defense cell in either team's column carries the given
     * difficulty tag. Lets the EASY / BRUTAL chips surface exploit spots in
     * one scan.
     *
     * @param  array<string, mixed>  $game
     */
    private function gameHasTag(array $game, string $tag): bool
    {
        foreach (['away_offense_panel', 'home_offense_panel'] as $panelKey) {
            $panel = $game[$panelKey] ?? [];
            if (! is_array($panel)) {
                continue;
            }
            foreach ($panel as $dto) {
                if ($dto === null) {
                    continue;
                }
                $cellTag = is_object($dto) ? ($dto->difficultyTag ?? null) : null;
                if ($cellTag === $tag) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * True when the game kicks off on Saturday or Sunday within the window.
     * Keeps "This weekend" meaning what the owner expects even on a Thursday
     * TNF-only visit.
     *
     * @param  array<string, mixed>  $game
     */
    private function matchesWeekend(array $game): bool
    {
        $date = (string) ($game['game_date'] ?? '');
        if ($date === '') {
            return false;
        }
        try {
            $dow = (int) CarbonImmutable::parse($date)->dayOfWeek;
        } catch (Throwable) {
            return false;
        }
        return $dow === CarbonImmutable::SATURDAY || $dow === CarbonImmutable::SUNDAY;
    }

    /**
     * Short kickoff label — "Thu 20:15" for later-in-window games, bare
     * "20:15" for today so the header already-reads-as-today without extra
     * noise.
     */
    private function kickoffLabelFor(string $date, string $time): string
    {
        if ($date === '') {
            return $time;
        }
        try {
            $dow = CarbonImmutable::parse($date)->format('D');
        } catch (Throwable) {
            return $time;
        }
        return trim($dow.' '.$time);
    }
}
