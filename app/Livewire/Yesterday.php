<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\SlateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Lazy;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * /yesterday — the scoring log. Yesterday's snapshotted top-8 podium
 * per sport, with hit/miss badges once the grader has run.
 *
 * Read-only. No mutation, no external calls — pure DB read against
 * slate_snapshots. If the grader hasn't run yet the picks show as
 * "pending" and the strike-rate line reads "grading in progress".
 */
#[Layout('layouts.owner-desktop')]
#[Lazy]
class Yesterday extends Component
{
    public string $sport = 'mlb';

    /**
     * Themed skeleton while the component hydrates. Same shape as the
     * real page (three stat tiles + list of pick rows) so nothing shifts
     * when real data lands.
     */
    public function placeholder(): View
    {
        return view('livewire.yesterday-placeholder');
    }

    public function setSport(string $sport): void
    {
        $this->sport = in_array($sport, ['mlb', 'nba', 'nfl', 'nhl'], true) ? $sport : 'mlb';
        unset($this->picks, $this->stats, $this->rolling7dRate);
    }

    #[Computed]
    public function targetDate(): string
    {
        return CarbonImmutable::now(config('app.timezone'))->subDay()->toDateString();
    }

    /**
     * @return Collection<int, SlateSnapshot>
     */
    #[Computed]
    public function picks(): Collection
    {
        return SlateSnapshot::query()
            ->where('date', $this->targetDate)
            ->where('sport', $this->sport)
            ->orderBy('rank')
            ->get();
    }

    /**
     * Aggregate hit/miss/pending counts + strike-rate string for the
     * summary header. Excludes ungraded rows from the denominator so
     * an in-progress night doesn't skew the number down.
     *
     * @return array{hits: int, misses: int, pending: int, rate: ?float}
     */
    #[Computed]
    public function stats(): array
    {
        $hits = 0;
        $misses = 0;
        $pending = 0;
        foreach ($this->picks as $p) {
            if ($p->hit === null) {
                $pending++;
            } elseif ($p->hit) {
                $hits++;
            } else {
                $misses++;
            }
        }
        $decided = $hits + $misses;
        return [
            'hits'    => $hits,
            'misses'  => $misses,
            'pending' => $pending,
            'rate'    => $decided > 0 ? round($hits / $decided * 100.0, 1) : null,
        ];
    }

    /**
     * Rolling 7-day strike rate for the header trend chip. Same
     * calc as `stats.rate` but over the last week of graded picks
     * on the current sport — a first "am I actually good at this"
     * number for the log.
     */
    #[Computed]
    public function rolling7dRate(): ?float
    {
        // subDays(6) → today plus previous 6 = 7 distinct dates in the
        // inclusive whereBetween. subDays(7) was off-by-one and covered
        // 8 dates while the UI called the number "7-day".
        $tz = config('app.timezone');
        $from = CarbonImmutable::now($tz)->subDays(6)->toDateString();
        $to   = CarbonImmutable::now($tz)->toDateString();

        $rows = SlateSnapshot::query()
            ->where('sport', $this->sport)
            ->whereBetween('date', [$from, $to])
            ->whereNotNull('hit')
            ->get(['hit']);

        if ($rows->isEmpty()) {
            return null;
        }
        $hits = $rows->where('hit', true)->count();
        return round($hits / $rows->count() * 100.0, 1);
    }

    public function render()
    {
        return view('livewire.yesterday');
    }
}
