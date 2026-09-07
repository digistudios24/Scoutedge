<?php

namespace Database\Factories;

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use App\Models\Flag;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Flag>
 *
 * FlagFactory — the single test-data on-ramp for the Flag SSoT.
 *
 * All *_date columns live in APP_TIMEZONE (America/New_York) per DB-DESIGN §2.
 * The factory ALWAYS sets both `flagged_date` and `window_closes_at` explicitly
 * so the Flag boot hook is a no-op — tests get exactly the dates they asked for,
 * with no timezone rounding surprises between "today at build time" and "today at
 * persist time."
 *
 * Founder brief mandates: default=active; states active/hit/miss/expired;
 * shape helpers forSport/highConfidence/mediumConfidence/watch;
 * date helpers filedOn/daysAgo/withWindow; plus decidedOn for streak fixtures.
 */
class FlagFactory extends Factory
{
    protected $model = Flag::class;

    /**
     * Default: an ACTIVE (verdict NULL) flag filed today, random sport / tier /
     * window. observation_note is capped at 200 chars (BR-007).
     */
    public function definition(): array
    {
        $tz = config('app.timezone') ?? 'America/New_York';
        $flaggedDate = Carbon::today($tz);
        $window = fake()->randomElement([1, 2, 3]);

        return [
            'user_id' => User::factory(),
            'player_name' => fake()->name(),
            'sport' => fake()->randomElement(Sport::values()),
            'team' => strtoupper(fake()->lexify('???')),
            'position' => fake()->randomElement(['DH', 'RF', 'CF', 'PG', 'SG', 'QB', 'RB', null]),
            'observation_note' => substr(fake()->sentence(12), 0, 200),
            'confidence_tier' => fake()->randomElement(ConfidenceTier::values()),
            'conversion_window_days' => $window,
            'flagged_date' => $flaggedDate->toDateString(),
            'window_closes_at' => $flaggedDate->copy()->addDays($window)->toDateString(),
            'verdict' => null,
            'verdict_date' => null,
        ];
    }

    // -----------------------------------------------------------------
    // Verdict states
    // -----------------------------------------------------------------

    public function active(): static
    {
        return $this->state(fn () => [
            'verdict' => null,
            'verdict_date' => null,
        ]);
    }

    public function hit(): static
    {
        return $this->state(function () {
            $tz = config('app.timezone') ?? 'America/New_York';

            // Default verdict_date = today; caller may override via decidedOn().
            return [
                'verdict' => Verdict::Hit->value,
                'verdict_date' => Carbon::today($tz)->toDateString(),
            ];
        });
    }

    public function miss(): static
    {
        return $this->state(function () {
            $tz = config('app.timezone') ?? 'America/New_York';

            return [
                'verdict' => Verdict::Miss->value,
                'verdict_date' => Carbon::today($tz)->toDateString(),
            ];
        });
    }

    /**
     * BR-006 — an expired flag's verdict_date is the day the window closed.
     */
    public function expired(): static
    {
        return $this->state(fn (array $attrs) => [
            'verdict' => Verdict::Expired->value,
            'verdict_date' => $attrs['window_closes_at'] ?? $attrs['flagged_date'],
        ]);
    }

    // -----------------------------------------------------------------
    // Shape helpers
    // -----------------------------------------------------------------

    public function forSport(string $sport): static
    {
        return $this->state(fn () => ['sport' => $sport]);
    }

    public function highConfidence(): static
    {
        return $this->state(fn () => ['confidence_tier' => ConfidenceTier::High->value]);
    }

    public function mediumConfidence(): static
    {
        return $this->state(fn () => ['confidence_tier' => ConfidenceTier::Medium->value]);
    }

    public function watch(): static
    {
        return $this->state(fn () => ['confidence_tier' => ConfidenceTier::Watch->value]);
    }

    /**
     * Kept for compatibility with any caller that used the earlier stub.
     */
    public function withConfidence(string $tier): static
    {
        return $this->state(fn () => ['confidence_tier' => $tier]);
    }

    // -----------------------------------------------------------------
    // Date helpers
    // -----------------------------------------------------------------

    /**
     * Set flagged_date and recompute window_closes_at from the current window.
     */
    public function filedOn(CarbonInterface|string $date): static
    {
        return $this->state(function (array $attrs) use ($date) {
            $filed = $date instanceof CarbonInterface
                ? $date->copy()->startOfDay()
                : Carbon::parse($date);

            $window = (int) ($attrs['conversion_window_days'] ?? 2);

            return [
                'flagged_date' => $filed->toDateString(),
                'window_closes_at' => $filed->copy()->addDays($window)->toDateString(),
            ];
        });
    }

    public function daysAgo(int $n): static
    {
        $tz = config('app.timezone') ?? 'America/New_York';

        return $this->filedOn(Carbon::today($tz)->subDays($n));
    }

    /**
     * Change the window length AND recompute window_closes_at from the
     * current flagged_date. Guards the 1/2/3 invariant (BR-004).
     */
    public function withWindow(int $days): static
    {
        return $this->state(function (array $attrs) use ($days) {
            $tz = config('app.timezone') ?? 'America/New_York';
            $filed = isset($attrs['flagged_date'])
                ? Carbon::parse($attrs['flagged_date'])
                : Carbon::today($tz);

            return [
                'conversion_window_days' => $days,
                'window_closes_at' => $filed->copy()->addDays($days)->toDateString(),
            ];
        });
    }

    /**
     * Convenience: force verdict + verdict_date to specific values. Useful
     * for streak/trend fixtures where verdict_date must be an exact day.
     */
    public function decidedOn(string $verdict, CarbonInterface|string $decidedOn): static
    {
        $date = $decidedOn instanceof CarbonInterface
            ? $decidedOn->toDateString()
            : Carbon::parse($decidedOn)->toDateString();

        return $this->state(fn () => [
            'verdict' => $verdict,
            'verdict_date' => $date,
        ]);
    }
}
