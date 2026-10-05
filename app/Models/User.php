<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Cashier\Billable;

/**
 * $fillable is intentionally limited to the Breeze-default trio.
 *
 * HARDENING-CHECKLIST §mass-assignment: `role` and `subscription_status`
 * MUST NOT be $fillable — those transition only through the artisan
 * commands in app/Console/Commands/Users/.
 */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasFactory, Notifiable;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'subscription_started_at' => 'datetime',
            // Daily digest opt-OUT flag. Nullable in the DB so a legacy
            // row with NULL still reads as "opted-in" via the accessor
            // in DailyDigestCommand (NULL === default-true semantics).
            'email_opt_in' => 'boolean',
        ];
    }

    // -----------------------------------------------------------------
    // Relationships
    // -----------------------------------------------------------------
    public function flags(): HasMany
    {
        return $this->hasMany(Flag::class);
    }

    /**
     * The owner's starred picks on /today. Daily lifecycle: the nightly
     * `watchlist:cleanup` command deletes anything with watched_on < today
     * so the set only ever reflects what's live right now. See
     * app/Services/Watchlist/WatchlistService.php.
     *
     * @return HasMany<WatchlistEntry>
     */
    public function watchlistEntries(): HasMany
    {
        return $this->hasMany(WatchlistEntry::class);
    }

    // -----------------------------------------------------------------
    // Role / subscription accessors
    // -----------------------------------------------------------------

    /**
     * Semantic alias — Aisha's PERMISSION-MATRIX writes `$user->is_owner`
     * (per FOUNDER-DECISIONS-LOG.md #C2). Keeps her code patterns intact
     * against a schema that stores role='owner'.
     */
    protected function isOwner(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->role === 'owner',
        );
    }

    protected function isSubscriber(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->role === 'subscriber',
        );
    }

    /**
     * True iff subscriber has an active/trialing status.
     * NOTE: the current enum in migration 000002 is
     *   ('none','active','cancelled','past_due') — 'trialing' is not yet
     *   an accepted DB value. Left in place so a future migration adding
     *   'trialing' turns this on automatically; harmless until then.
     */
    protected function hasActiveSubscription(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->role === 'subscriber'
                && in_array($this->subscription_status, ['active', 'trialing'], true),
        );
    }
}
