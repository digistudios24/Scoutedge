<?php

namespace App\Models;

use App\Enums\ConfidenceTier;
use App\Enums\Sport;
use App\Enums\Verdict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * The Flag model — SSoT for The Scouting Log.
 *
 * BR-001: one row per flag, verdict is a field update.
 * BR-002: this model is a data carrier only; no cached stats/aggregates live on
 *         the model. All stats are computed live from `flags` by FlagService.
 * BR-006: expiry is deterministic — window_closes_at = flagged_date + window
 *         (enforced in the `creating` boot hook when the caller omits it).
 *
 * `user_id` is intentionally NOT $fillable — mass-assignment protection.
 * Associate the owner via the relationship: `$user->flags()->create($data)`.
 *
 * See docs/database/DB-DESIGN.md, docs/database/QUERY-PATTERNS.md.
 */
class Flag extends Model
{
    /** @use HasFactory<\Database\Factories\FlagFactory> */
    use HasFactory;

    protected $fillable = [
        'player_name',
        'sport',
        'team',
        'position',
        'observation_note',
        'confidence_tier',
        'conversion_window_days',
        'flagged_date',
        'window_closes_at',
        'verdict',
        'verdict_date',
        // BR-016 — odds tracking
        'odds_at_flag',
        'odds_at_close',
        // BR-017 — sport-specific factor snapshot
        'sport_data',
        // BR-018 — mechanical tier assignment
        'factors_aligned',
        'factors_total',
        // Bankroll tracking — 2026-09-27
        'units_staked',
        'units_result',
    ];

    protected function casts(): array
    {
        return [
            'sport' => Sport::class,
            'confidence_tier' => ConfidenceTier::class,
            'verdict' => Verdict::class,
            'conversion_window_days' => 'integer',
            'flagged_date' => 'date',
            'window_closes_at' => 'date',
            'verdict_date' => 'date',
            'odds_at_flag' => 'integer',
            'odds_at_close' => 'integer',
            'sport_data' => 'array',
            'factors_aligned' => 'integer',
            'factors_total' => 'integer',
            'units_staked' => 'float',
            'units_result' => 'float',
        ];
    }

    // -----------------------------------------------------------------
    // Boot hook — deterministic derivation of window_closes_at (BR-006).
    // -----------------------------------------------------------------
    protected static function booted(): void
    {
        static::creating(function (Flag $flag): void {
            if (empty($flag->flagged_date)) {
                $flag->flagged_date = Carbon::today(config('app.timezone'));
            }

            if (empty($flag->window_closes_at) && ! empty($flag->conversion_window_days)) {
                $base = $flag->flagged_date instanceof Carbon
                    ? $flag->flagged_date->copy()
                    : Carbon::parse($flag->flagged_date);

                $flag->window_closes_at = $base->addDays((int) $flag->conversion_window_days);
            }
        });
    }

    // -----------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // -----------------------------------------------------------------
    // Scopes — mirror docs/database/QUERY-PATTERNS.md so they hit the
    // composite indexes Ingrid designed. Do NOT deviate from the (user_id,
    // verdict, …) shape without amending DB-DESIGN.md first.
    // -----------------------------------------------------------------

    /** Active (verdict IS NULL). Aliased as pending() for readability. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('verdict');
    }

    public function scopePending(Builder $q): Builder
    {
        return $q->whereNull('verdict');
    }

    /** Owner-decided (Hit/Miss) — the set that counts for hit-rate. */
    public function scopeDecided(Builder $q): Builder
    {
        return $q->whereIn('verdict', Verdict::decided());
    }

    public function scopeExpired(Builder $q): Builder
    {
        return $q->where('verdict', Verdict::Expired->value);
    }

    public function scopeHits(Builder $q): Builder
    {
        return $q->where('verdict', Verdict::Hit->value);
    }

    public function scopeMisses(Builder $q): Builder
    {
        return $q->where('verdict', Verdict::Miss->value);
    }

    public function scopeForUser(Builder $q, int $userId): Builder
    {
        return $q->where('user_id', $userId);
    }

    public function scopeBySport(Builder $q, string $sport): Builder
    {
        return $q->where('sport', $sport);
    }

    public function scopeByConfidence(Builder $q, string $tier): Builder
    {
        return $q->where('confidence_tier', $tier);
    }

    public function scopeExpiringToday(Builder $q): Builder
    {
        return $q->whereNull('verdict')
            ->whereDate('window_closes_at', Carbon::today(config('app.timezone')));
    }

    /** Active flags whose window has already closed (candidates for expiry sweep). */
    public function scopeClosedWithoutVerdict(Builder $q): Builder
    {
        return $q->whereNull('verdict')
            ->whereDate('window_closes_at', '<', Carbon::today(config('app.timezone')));
    }

    public function scopeFiledBetween(Builder $q, $start, $end): Builder
    {
        return $q->whereBetween('flagged_date', [$start, $end]);
    }

    public function scopeDecidedBetween(Builder $q, $start, $end): Builder
    {
        return $q->whereIn('verdict', Verdict::decided())
            ->whereBetween('verdict_date', [$start, $end]);
    }
}
