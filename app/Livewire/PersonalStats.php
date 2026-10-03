<?php

namespace App\Livewire;

use App\Services\FlagService;
use App\Services\Patterns\PatternMiningService;
use App\Services\Stats\BankrollTrendService;
use App\Services\Stats\EngineCalibrationService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * PersonalStats — the proof engine (Screen 3).
 *
 * Every number rendered here is computed LIVE from FlagService on every
 * request (SSOT §BR-002 / ADR-003 — stats never cached). Livewire's
 * `#[Computed]` memoizes per-render only, which is per-request and thus
 * compliant; it does not persist across requests.
 *
 * Route `/stats` is behind `['auth','owner']` already. mount() adds
 * defense-in-depth 403 if someone rewires the route later.
 */
#[Layout('layouts.owner-desktop')]
#[Title('The record · ScoutEdge')]
class PersonalStats extends Component
{
    /** Time window in days. Closed set {30, 60, 90}. Default 60. */
    public int $range = 60;

    /** Which sport's engine calibration table to display. 'mlb' | 'nfl'. */
    public string $calibrationSport = 'mlb';

    public function setCalibrationSport(string $sport): void
    {
        $this->calibrationSport = in_array($sport, ['mlb', 'nba', 'nfl', 'nhl'], true) ? $sport : 'mlb';
        unset($this->engineOverall, $this->engineByTier, $this->engineByVegasHeat, $this->engineByRank);
    }

    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    // -----------------------------------------------------------------
    // Actions
    // -----------------------------------------------------------------

    /**
     * Segmented-control setter. Closed to {30, 60, 90}; anything else is
     * a silent no-op (ignore rather than 4xx on a stray click). Unsets
     * every computed property so the next render recomputes against the
     * new window.
     */
    public function setRange(int $days): void
    {
        if (! in_array($days, [30, 60, 90], true)) {
            return;
        }

        $this->range = $days;

        // Blow away the per-render memo so the newly-rendered numbers
        // match the new window. #[Computed] props are session-scoped
        // during a single Livewire update, so we clear them explicitly.
        unset(
            $this->totals,
            $this->overallRate,
            $this->previousRate,
            $this->bySport,
            $this->byConfidence,
            $this->byWindow,
            $this->byObservationType,
            $this->byDayLag,
            $this->averageCLV,
            $this->trend,
            $this->streak,
            $this->hasEnoughData,
            $this->delta,
            $this->engineOverall,
            $this->engineByTier,
            $this->engineByVegasHeat,
            $this->engineByRank,
            $this->bankroll,
            $this->bankrollTrend,
            $this->myPatterns,
        );
    }

    // -----------------------------------------------------------------
    // Computed — every method calls FlagService fresh; the framework
    // memoizes per render (not per request boundary).
    // -----------------------------------------------------------------

    private function svc(): FlagService
    {
        return app(FlagService::class);
    }

    /** @return array{logged:int, decided:int, pending:int, expired:int} */
    #[Computed]
    public function totals(): array
    {
        return $this->svc()->totals(auth()->user(), $this->range);
    }

    #[Computed]
    public function overallRate(): ?float
    {
        return $this->svc()->overallHitRate(auth()->user(), $this->range);
    }

    /**
     * The previous implementation compared the current R-day rate to the
     * rate over 2R days — but that 2R window INCLUDES the current R
     * window, so the delta was systematically damped or wrong-signed
     * (see previous docblock apologizing for it). Rather than ship a
     * lie, we return null here until FlagService exposes raw hit/miss
     * counts so a real prior-half rate can be computed by subtraction.
     *
     * The blade already handles null (delta pill hides). No behaviour
     * change for the reader; correctness change for the number.
     */
    #[Computed]
    public function previousRate(): ?float
    {
        return null;
    }

    #[Computed]
    public function delta(): ?float
    {
        return null;
    }

    /** @return array<string, float|null> */
    #[Computed]
    public function bySport(): array
    {
        return $this->svc()->hitRateBySport(auth()->user(), $this->range);
    }

    /** @return array<string, float|null> */
    #[Computed]
    public function byConfidence(): array
    {
        return $this->svc()->hitRateByConfidence(auth()->user(), $this->range);
    }

    /** @return array<int, float|null> */
    #[Computed]
    public function byWindow(): array
    {
        return $this->svc()->hitRateByWindow(auth()->user(), $this->range);
    }

    /**
     * Hit rate by observation type (SSOT BR-018 amended):
     * eye_test_only | data_backed | both. NULL bucket = no decided
     * flags of that type in range.
     *
     * @return array{eye_test_only:?float, data_backed:?float, both:?float}
     */
    #[Computed]
    public function byObservationType(): array
    {
        return $this->svc()->hitRateByObservationType(auth()->user(), $this->range);
    }

    /**
     * Hit rate by day lag (verdict_date − flagged_date). Buckets:
     * '0d' | '1d' | '2d+'. NULL bucket = no decided flags in that
     * lag within range.
     *
     * @return array{'0d':?float, '1d':?float, '2d+':?float}
     */
    #[Computed]
    public function byDayLag(): array
    {
        return $this->svc()->hitRateByDayLag(auth()->user(), $this->range);
    }

    /**
     * Average closing-line-value delta across decided flags with both
     * odds_at_flag and odds_at_close present. Positive = you beat the
     * closing line. NULL when no qualifying flags in range.
     */
    #[Computed]
    public function averageCLV(): ?float
    {
        return $this->svc()->averageCLV(auth()->user(), $this->range);
    }

    /** @return array<int, array{date:string, rate:float|null}> */
    #[Computed]
    public function trend(): array
    {
        return $this->svc()->trendSeries(auth()->user(), $this->range, 7);
    }

    /** @return array{type: string|null, count: int, sport: string|null} */
    #[Computed]
    public function streak(): array
    {
        return $this->svc()->currentStreak(auth()->user());
    }

    /**
     * Design's early-data threshold (README §"Screen 3 — Empty / early-data"):
     * hide the sparkline + delta pill until at least 10 flags have been
     * decided. Below that the numbers wobble too much to be meaningful.
     */
    #[Computed]
    public function hasEnoughData(): bool
    {
        return $this->totals()['decided'] >= 10;
    }

    // -----------------------------------------------------------------
    // Engine calibration — measures the /today ENGINE, not the user's
    // own logged Flags. Reads slate_snapshots directly. Only computed
    // when the section is rendered (Livewire defers #[Computed]).
    // -----------------------------------------------------------------

    private function calibration(): EngineCalibrationService
    {
        return app(EngineCalibrationService::class);
    }

    /**
     * Overall engine strike rate for the selected sport in the current window.
     *
     * @return array{rate: ?float, sample: int, hits: int}
     */
    #[Computed]
    public function engineOverall(): array
    {
        return $this->calibration()->overall($this->calibrationSport, $this->range);
    }

    /**
     * Hit rate per tier — the calibration table the whole scoring
     * engine hinges on. If "elite" is only 15% and "target" is 35%
     * something is inverted; if they line up ascending, the tier
     * system is working.
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    #[Computed]
    public function engineByTier(): array
    {
        return $this->calibration()->byTier($this->calibrationSport, $this->range);
    }

    /**
     * Hit rate by Vegas heat bucket.
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    #[Computed]
    public function engineByVegasHeat(): array
    {
        return $this->calibration()->byVegasHeat($this->calibrationSport, $this->range);
    }

    /**
     * Hit rate by podium rank bucket.
     *
     * @return array<string, array{rate: ?float, sample: int, hits: int}>
     */
    #[Computed]
    public function engineByRank(): array
    {
        return $this->calibration()->byRank($this->calibrationSport, $this->range);
    }

    /**
     * Running bankroll P&L in units over the current range.
     *
     * Sums `units_result` on decided flags for the authenticated user
     * across `$this->range` days ending today. Nulls are skipped
     * (historical flags without a stake) so the number reads honestly:
     * "here's what your STAKED flags returned."
     *
     * @return array{units: float, decided: int}
     */
    #[Computed]
    public function bankroll(): array
    {
        $tz = config('app.timezone');
        $from = \Carbon\CarbonImmutable::now($tz)->subDays($this->range)->toDateString();

        $rows = \App\Models\Flag::query()
            ->forUser((int) auth()->id())
            ->whereIn('verdict', ['hit', 'miss'])
            ->whereNotNull('units_result')
            ->whereDate('verdict_date', '>=', $from)
            ->get(['units_result']);

        $sum = 0.0;
        foreach ($rows as $r) {
            $sum += (float) $r->units_result;
        }
        return ['units' => round($sum, 2), 'decided' => $rows->count()];
    }

    /**
     * Hit rate by player across the current window. Returns the top 5
     * best (hot) and top 5 worst (cold) players by rate, each with
     * ≥3 decided flags so one-off outliers don't dominate.
     *
     * @return array{hot: array<int, array<string, mixed>>, cold: array<int, array<string, mixed>>}
     */
    #[Computed]
    public function byPlayer(): array
    {
        $all = $this->svc()->hitRateByPlayer(auth()->user(), $this->range, minSample: 3);
        if ($all === []) {
            return ['hot' => [], 'cold' => []];
        }
        return [
            'hot'  => array_slice($all, 0, 5),
            'cold' => array_slice(array_reverse($all), 0, 5),
        ];
    }

    /**
     * CLV-overlaid bankroll trend — the proof surface at the top of /stats.
     *
     * Returns `['points' => [...], 'kpis' => [...]]`. The blade reads it
     * once, draws the chart from `points`, and shows the three tiles from
     * `kpis`. Null `avg_clv` / sub-threshold `flags_with_clv` triggers
     * the "add close odds on the Decided page" empty state.
     *
     * @return array{
     *   points: array<int, array{date:string, cum_roi:float, rolling_clv:?float}>,
     *   kpis: array{current_roi: ?float, avg_clv: ?float, flags_graded: int, flags_with_clv: int}
     * }
     */
    #[Computed]
    public function bankrollTrend(): array
    {
        return app(BankrollTrendService::class)->timeseries(auth()->user(), $this->range);
    }

    /**
     * "My Patterns" — factor-combo hit rates mined from the user's own
     * decided flag log. The strategic moat surface: a Rudebets-style
     * projection competitor cannot copy this because they have no user
     * log to mine. Fail-soft via the service.
     *
     * @return array{
     *   hot:  array<int, array{sport:string, combo:array<int, array{factor:string, value:mixed}>, hits:int, decided:int, rate:float}>,
     *   cold: array<int, array{sport:string, combo:array<int, array{factor:string, value:mixed}>, hits:int, decided:int, rate:float}>
     * }
     */
    #[Computed]
    public function myPatterns(): array
    {
        return app(PatternMiningService::class)->mine(auth()->user(), $this->range);
    }

    public function render()
    {
        return view('livewire.personal-stats');
    }
}
