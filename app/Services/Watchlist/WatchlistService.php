<?php

declare(strict_types=1);

namespace App\Services\Watchlist;

use App\Models\User;
use App\Models\WatchlistEntry;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * WatchlistService — write path for the per-user "star a pick to come
 * back to later today" surface. Pure DB mutation; no cache invalidation
 * because the watchlist read is a cheap indexed scan on
 * (user_id, watched_on).
 *
 * The unique index (user_id, sport, player_name, watched_on) means the
 * toggle semantics are enforced in two layers:
 *   · the service checks `isWatched()` and deletes when already present;
 *   · a QueryException from a racing double-click (two tabs) is caught
 *     and treated as "already watched → removed" — the UX stays stable.
 */
class WatchlistService
{
    /**
     * Toggle a pick on the user's watchlist for today. Returns true when
     * the pick was ADDED, false when it was removed. Idempotent against
     * a double-click race via the unique index + QueryException catch.
     *
     * `$pick` is the slate-shaped array that the pick-card component
     * renders — we read the handful of fields the watchlist page needs
     * and snapshot the rest into `payload` so the /watchlist row can
     * render without a second slate fetch.
     *
     * @param  array<string, mixed>  $pick
     */
    public function toggle(User $user, array $pick, string $sport): bool
    {
        $sport      = strtoupper(trim($sport));
        $playerName = (string) ($pick['name'] ?? '');
        if ($playerName === '') {
            return false;
        }

        $today = $this->today();

        // Existing row for this player today → remove and return false.
        $existing = WatchlistEntry::query()
            ->where('user_id', $user->id)
            ->where('sport', $sport)
            ->where('player_name', $playerName)
            ->whereDate('watched_on', $today)
            ->first();

        if ($existing !== null) {
            $existing->delete();
            return false;
        }

        // Snapshot — enough for the /watchlist page to render score /
        // tier / fair odds / implied without re-reading the slate.
        // Null-safe at the view layer so missing keys never 500.
        $payload = $this->snapshotFor($pick, $sport);

        try {
            $user->watchlistEntries()->create([
                'sport'       => $sport,
                'player_name' => $playerName,
                'team'        => $this->trimOrNull($pick['team'] ?? null, 16),
                'position'    => $this->trimOrNull($pick['position'] ?? null, 8),
                'market'      => $this->marketLabelFor($sport),
                'external_id' => $this->externalIdFrom($pick),
                'payload'     => $payload,
                'watched_on'  => $today,
            ]);
            return true;
        } catch (QueryException $e) {
            // Dedup race (unique index tripped). The user's intent is
            // "I clicked a second time" → remove. Safer than looking
            // the user in the eye and saying "nothing happened."
            Log::info('WatchlistService::toggle unique-index race → removing', [
                'user_id'     => $user->id,
                'sport'       => $sport,
                'player_name' => $playerName,
                'ex'          => $e::class,
            ]);
            WatchlistEntry::query()
                ->where('user_id', $user->id)
                ->where('sport', $sport)
                ->where('player_name', $playerName)
                ->whereDate('watched_on', $today)
                ->delete();
            return false;
        }
    }

    /**
     * Today's watchlist for the user, grouped by sport in the DB sort
     * (sport ASC, then created_at DESC so the most-recently starred pick
     * is top of each sport block). Returned eager so the view's `@foreach`
     * doesn't re-query per iteration.
     *
     * @return Collection<int, WatchlistEntry>
     */
    public function entriesForToday(User $user): Collection
    {
        return WatchlistEntry::query()
            ->where('user_id', $user->id)
            ->whereDate('watched_on', $this->today())
            ->orderBy('sport')
            ->orderByDesc('created_at')
            ->get();
    }

    /**
     * Point check — "is this player on this user's watchlist today?"
     * Used by the pick card's star-icon state. Keyed on
     * (user_id, sport, player_name, watched_on) — the unique index.
     */
    public function isWatched(User $user, string $sport, string $playerName, ?string $watchedOn = null): bool
    {
        $sport = strtoupper(trim($sport));
        if ($playerName === '') {
            return false;
        }

        $day = $watchedOn !== null && $watchedOn !== '' ? $watchedOn : $this->today();

        return WatchlistEntry::query()
            ->where('user_id', $user->id)
            ->where('sport', $sport)
            ->where('player_name', $playerName)
            ->whereDate('watched_on', $day)
            ->exists();
    }

    /**
     * Delete every watchlist entry with watched_on strictly before the
     * cutoff. The cleanup command passes today-at-midnight; the sweep
     * removes yesterday and everything older. Returns the row count so
     * the command can log it.
     */
    public function clearOlderThan(CarbonImmutable $cutoff): int
    {
        return WatchlistEntry::query()
            ->whereDate('watched_on', '<', $cutoff->toDateString())
            ->delete();
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** Current date in APP_TIMEZONE as Y-m-d. One place so tests can pin it. */
    private function today(): string
    {
        return CarbonImmutable::now(config('scoutedge.timezone', config('app.timezone')))->toDateString();
    }

    /**
     * The sport-native player id in whatever shape the slate carried it.
     * Returned as a string so one column covers all four sports.
     *
     * @param  array<string, mixed>  $pick
     */
    private function externalIdFrom(array $pick): ?string
    {
        foreach (['mlb_id', 'espn_id', 'nhl_id', 'nba_id'] as $key) {
            $v = $pick[$key] ?? null;
            if (is_numeric($v) && (int) $v > 0) {
                return (string) (int) $v;
            }
        }
        return null;
    }

    /**
     * Market label matches EdgeBoard::marketLabelFor so the two surfaces
     * read the same name for the same bet. Hard-coded per sport in v1 —
     * the slate carries one market per card today.
     */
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

    /**
     * Minimal, flat snapshot. Captures just the fields the /watchlist
     * page actually renders (score, tier, team-implied, headshot, fair
     * odds inputs). We deliberately DO NOT persist the full pick array
     * — payloads churn with each slate rebuild and bloat the row.
     *
     * @param  array<string, mixed>  $pick
     * @return array<string, mixed>
     */
    private function snapshotFor(array $pick, string $sport): array
    {
        // Pull the sport-specific score block — only one of these is
        // present on any given pick row.
        $scoreBlock = is_array($pick['hrScore']   ?? null) ? $pick['hrScore']
            : (is_array($pick['tdScore']   ?? null) ? $pick['tdScore']
            : (is_array($pick['goalScore'] ?? null) ? $pick['goalScore']
            : (is_array($pick['nbaScore']  ?? null) ? $pick['nbaScore']
            : [])));

        return [
            'score'             => is_numeric($scoreBlock['score'] ?? null) ? (int) $scoreBlock['score'] : null,
            'tier'              => isset($scoreBlock['tier']) ? (string) $scoreBlock['tier'] : null,
            'team_implied'      => is_numeric($pick['team_implied'] ?? null) ? (float) $pick['team_implied'] : null,
            'team_implied_tier' => isset($pick['team_implied_tier']) ? (string) $pick['team_implied_tier'] : null,
            'headshot'          => isset($pick['headshot']) ? (string) $pick['headshot'] : null,
        ];
    }

    private function trimOrNull(mixed $value, int $max): ?string
    {
        if ($value === null) {
            return null;
        }
        $s = trim((string) $value);
        if ($s === '') {
            return null;
        }
        return mb_substr($s, 0, $max);
    }
}
