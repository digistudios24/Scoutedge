<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Models\User;
use App\Services\Watchlist\WatchlistService;
use Illuminate\Support\Collection;
use Illuminate\View\View;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * /watchlist — the per-user "come back to these later today" surface.
 *
 * Reads every WatchlistEntry the owner has for today, grouped by sport
 * in the view. Row-level actions are:
 *   · Flag this → redirect to /flags/new with query prefills so FlagLog
 *     can pre-fill player + team + sport + external id.
 *   · Dismiss   → WatchlistService::toggle removes the entry; the list
 *     re-renders because `entries` is a #[Computed].
 *
 * Owner-only. Nightly cleanup via `watchlist:cleanup` means a stale
 * entry never shows up here across days — the list auto-empties.
 */
#[Layout('layouts.owner-desktop')]
#[Title('Watchlist · ScoutEdge')]
class WatchlistPage extends Component
{
    public function mount(): void
    {
        abort_unless(auth()->user()?->role === 'owner', 403);
    }

    /**
     * All of this user's watchlist entries for today. The Computed cache
     * is cleared after each toggle so a Dismiss click immediately drops
     * the row.
     *
     * @return Collection<int, \App\Models\WatchlistEntry>
     */
    #[Computed]
    public function entries(): Collection
    {
        /** @var User $user */
        $user = auth()->user();
        return app(WatchlistService::class)->entriesForToday($user);
    }

    /**
     * Entries bucketed by sport in a stable order (MLB → NFL → NHL →
     * NBA → anything else alphabetical) so the page always reads the
     * same way regardless of which sport was starred first.
     *
     * @return array<string, Collection<int, \App\Models\WatchlistEntry>>
     */
    #[Computed]
    public function entriesBySport(): array
    {
        $order = ['MLB' => 0, 'NFL' => 1, 'NHL' => 2, 'NBA' => 3];
        $groups = $this->entries->groupBy(fn ($e) => (string) $e->sport);

        $out = [];
        foreach ($groups->keys()->sort(function ($a, $b) use ($order) {
            $ao = $order[$a] ?? 99;
            $bo = $order[$b] ?? 99;
            if ($ao === $bo) {
                return strcmp((string) $a, (string) $b);
            }
            return $ao <=> $bo;
        }) as $sport) {
            $out[(string) $sport] = $groups[$sport];
        }
        return $out;
    }

    /**
     * Dismiss a single watchlist entry. We rebuild a minimal pick array
     * (just name + ids + team) and let WatchlistService::toggle delete
     * the matching row — same path the star-icon uses in reverse.
     */
    public function dismiss(int $entryId): void
    {
        /** @var User $user */
        $user = auth()->user();
        $entry = $user->watchlistEntries()->whereKey($entryId)->first();
        if ($entry === null) {
            return;
        }

        // Reconstruct enough of the slate shape for toggle() to find and
        // delete the row. toggle() keys on (user, sport, player_name,
        // watched_on) — the rest of the array is only read on INSERT.
        $pick = [
            'name' => (string) $entry->player_name,
            'team' => $entry->team,
        ];
        app(WatchlistService::class)->toggle($user, $pick, (string) $entry->sport);

        unset($this->entries, $this->entriesBySport);
    }

    /**
     * Jump into FlagLog with query-string prefills so the owner's
     * "star → think → flag" loop is one soft nav. Mirrors Today::flagPlayer
     * but reads the destination fields off the WatchlistEntry row rather
     * than the slate.
     */
    public function flagEntry(int $entryId): void
    {
        /** @var User $user */
        $user = auth()->user();
        $entry = $user->watchlistEntries()->whereKey($entryId)->first();
        if ($entry === null) {
            return;
        }

        $sport = strtoupper((string) $entry->sport);
        $extId = is_numeric($entry->external_id) ? (int) $entry->external_id : null;

        $params = [
            'player' => (string) $entry->player_name,
            'team'   => (string) ($entry->team ?? ''),
            'sport'  => $sport,
        ];
        if ($entry->position !== null && $entry->position !== '') {
            $params['position'] = (string) $entry->position;
        }
        if ($extId !== null && $extId > 0) {
            $idKey = match ($sport) {
                'MLB' => 'mlb_id',
                'NFL' => 'espn_id',
                'NHL' => 'nhl_id',
                'NBA' => 'nba_id',
                default => null,
            };
            if ($idKey !== null) {
                $params[$idKey] = $extId;
            }
        }

        $this->redirectRoute('flags.new', $params, navigate: true);
    }

    public function render(): View
    {
        return view('livewire.watchlist');
    }
}
