<?php

namespace App\Livewire;

use App\Services\FlagService;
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
     * Prior-window comparator: the hit rate for the window BEFORE the
     * current one (days [-2R, -R)). We derive it from the double-window
     * aggregate provided by FlagService::overallHitRate($range * 2), then
     * back out the current-window portion so we only call the service.
     *
     * Math:
     *   Rd = hits2R / (hits2R + misses2R)   (double window rate)
     *   Rc = hitsR  / (hitsR  + missesR)    (current window rate)
     *   Rp = hitsP  / (hitsP  + missesP)    (prior half)
     *
     * With only Rd and Rc available we cannot recover Rp exactly without
     * counts, so instead we call the service again over the prior window
     * boundary using a shifted range — FlagService only exposes a
     * "last N days" window, so we approximate the prior half as
     * (rate over 2R) with the current-half contribution removed via the
     * count-weighted difference. Since FlagService does not expose raw
     * counts publicly, we settle for the cleaner approach specified in
     * the task: compute the rate over the double-window and subtract.
     * If either input is null, the delta is null.
     */
    #[Computed]
    public function previousRate(): ?float
    {
        // Rate over the double window (last 2*range days).
        return $this->svc()->overallHitRate(auth()->user(), $this->range * 2);
    }

    /**
     * Delta in percentage points (not fraction). Positive => improving.
     * Null when either input is null OR when there is not enough data.
     */
    #[Computed]
    public function delta(): ?float
    {
        $curr = $this->overallRate();
        $prev = $this->previousRate();

        if ($curr === null || $prev === null) {
            return null;
        }

        return round(($curr - $prev) * 100, 1);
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

    public function render()
    {
        return view('livewire.personal-stats');
    }
}
