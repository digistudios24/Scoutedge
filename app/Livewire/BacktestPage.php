<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Services\Backtest\FilterCalibrationService;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * /backtest — "which combinations of model attributes actually hit?"
 *
 * Lets the owner build a custom filter against slate_snapshots and read
 * the empirical hit rate for that exact filter across a chosen window.
 * Owner-gated via route middleware + mount(). READ-ONLY — nothing on
 * this page writes to slate_snapshots or any other store.
 *
 * Every chip + slider is a `#[Url]`-persisted property so filter state
 * survives soft nav and is shareable (Daniel can bookmark a filter he
 * trusts). Chip clicks reset the per-render Computed memo so the
 * numbers reflect the new filter immediately.
 */
#[Layout('layouts.owner-desktop')]
#[Title('Backtest · ScoutEdge')]
class BacktestPage extends Component
{
    /** Sport filter — 'all' or one of mlb/nfl/nhl/nba (lowercase). */
    #[Url(as: 'sport', except: 'all')]
    public string $sport = 'all';

    /** Window in days — closed set {30, 60, 90, 180}, default 60. */
    #[Url(as: 'd', except: 60)]
    public int $days = 60;

    /** Tier filter — all / elite / elite_target / watch_plus. */
    #[Url(as: 'tier', except: 'all')]
    public string $tier = 'all';

    /** Minimum model score 0-100. */
    #[Url(as: 'score', except: 0)]
    public int $minScore = 0;

    /** Rank filter — top1 / top3 / top8. */
    #[Url(as: 'rank', except: 'top8')]
    public string $rank = 'top8';

    /** Team-implied minimum (runs for MLB, points for NFL, goals for NHL/NBA). */
    #[Url(as: 'imp', except: 0.0)]
    public float $minImplied = 0.0;

    /** Medal filter — any / gold / any_medal. */
    #[Url(as: 'medal', except: 'any')]
    public string $medal = 'any';

    /** Position filter — only applied when a single sport is selected. */
    #[Url(as: 'pos', except: '')]
    public string $position = '';

    private const SPORT_OPTIONS = ['all', 'mlb', 'nfl', 'nhl', 'nba'];
    private const DAY_OPTIONS = [30, 60, 90, 180];
    private const TIER_OPTIONS = ['all', 'elite', 'elite_target', 'watch_plus'];
    private const RANK_OPTIONS = ['top1', 'top3', 'top8'];
    private const MEDAL_OPTIONS = ['any', 'gold', 'any_medal'];

    private const POSITIONS_BY_SPORT = [
        'mlb' => [], // We don't gate MLB by position in this surface — hitters mostly share buckets.
        'nfl' => ['QB', 'RB', 'WR', 'TE'],
        'nhl' => ['C', 'LW', 'RW', 'D'],
        'nba' => ['PG', 'SG', 'SF', 'PF', 'C'],
    ];

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    // -----------------------------------------------------------------
    // Chip-click setters. Each one validates the input against its
    // closed option set and then blows the Computed memo so the next
    // render reflects the new filter.
    // -----------------------------------------------------------------

    public function setSport(string $sport): void
    {
        $s = strtolower($sport);
        if (! in_array($s, self::SPORT_OPTIONS, true)) {
            return;
        }
        $this->sport = $s;
        // Clear position when sport changes — the chip set differs.
        $this->position = '';
        unset($this->result);
    }

    public function setDays(int $days): void
    {
        if (! in_array($days, self::DAY_OPTIONS, true)) {
            return;
        }
        $this->days = $days;
        unset($this->result);
    }

    public function setTier(string $tier): void
    {
        if (! in_array($tier, self::TIER_OPTIONS, true)) {
            return;
        }
        $this->tier = $tier;
        unset($this->result);
    }

    public function setMinScore(int $score): void
    {
        $this->minScore = max(0, min(100, $score));
        unset($this->result);
    }

    public function setRank(string $rank): void
    {
        if (! in_array($rank, self::RANK_OPTIONS, true)) {
            return;
        }
        $this->rank = $rank;
        unset($this->result);
    }

    public function setMinImplied(float $value): void
    {
        $this->minImplied = max(0.0, min(6.0, $value));
        unset($this->result);
    }

    public function setMedal(string $medal): void
    {
        if (! in_array($medal, self::MEDAL_OPTIONS, true)) {
            return;
        }
        $this->medal = $medal;
        unset($this->result);
    }

    public function setPosition(string $position): void
    {
        $sport = strtolower($this->sport);
        $allowed = self::POSITIONS_BY_SPORT[$sport] ?? [];
        if ($position === '' || in_array($position, $allowed, true)) {
            $this->position = $position;
            unset($this->result);
        }
    }

    public function resetFilters(): void
    {
        $this->sport = 'all';
        $this->days = 60;
        $this->tier = 'all';
        $this->minScore = 0;
        $this->rank = 'top8';
        $this->minImplied = 0.0;
        $this->medal = 'any';
        $this->position = '';
        unset($this->result);
    }

    // -----------------------------------------------------------------
    // Computed
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    #[Computed]
    public function result(): array
    {
        return app(FilterCalibrationService::class)->calibrate(
            $this->filtersPayload(),
            $this->days,
            $this->sport === 'all' ? null : $this->sport,
        );
    }

    /** Positions available for the current sport (empty when sport = all). */
    #[Computed]
    public function positionOptions(): array
    {
        return self::POSITIONS_BY_SPORT[strtolower($this->sport)] ?? [];
    }

    /**
     * The payload handed to the service — centralized so the test can
     * assert the Livewire wiring without duplicating the key names.
     *
     * @return array<string, mixed>
     */
    public function filtersPayload(): array
    {
        return [
            'tier'             => $this->tier,
            'min_score'        => $this->minScore,
            'rank'             => $this->rank,
            'min_team_implied' => $this->minImplied,
            'medal'            => $this->medal,
            'position'         => $this->position !== '' ? $this->position : null,
        ];
    }

    public function render(): View
    {
        return view('livewire.backtest');
    }
}
