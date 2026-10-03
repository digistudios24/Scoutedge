<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Watchlist\WatchlistService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * watchlist:cleanup — nightly sweep for watchlist_entries.
 *
 * Deletes every row where watched_on < today (in APP_TIMEZONE). The
 * watchlist is a TODAY-only surface by design — stars are a quick "come
 * back to this one later today" shortcut, not a long-term shortlist.
 *
 * Fail-soft: any DB error is logged and the command exits SUCCESS so a
 * transient failure doesn't retry on the scheduler and double-sweep.
 *
 * Scheduled daily at 03:00 ET in routes/console.php — after the latest
 * Pacific game ends (approx 01:30 ET max) and well before the 08:00 ET
 * slate warm, so a /today visit in the morning never collides with a
 * mid-flight sweep.
 */
class WatchlistCleanupCommand extends Command
{
    protected $signature = 'watchlist:cleanup';

    protected $description = 'Delete yesterday-and-older watchlist entries (nightly).';

    public function handle(WatchlistService $watchlist): int
    {
        $cutoff = CarbonImmutable::now(config('scoutedge.timezone', config('app.timezone')))
            ->startOfDay();

        try {
            $removed = $watchlist->clearOlderThan($cutoff);
            $this->info("Removed {$removed} stale watchlist entries (cutoff " . $cutoff->toDateString() . ').');
            Log::info('watchlist.cleanup', [
                'removed' => $removed,
                'cutoff'  => $cutoff->toDateString(),
            ]);
        } catch (Throwable $e) {
            Log::warning('watchlist:cleanup failed — stale entries will linger until the next run', [
                'ex'  => $e::class,
                'msg' => $e->getMessage(),
            ]);
            $this->warn('watchlist:cleanup failed — see log. Exiting SUCCESS to avoid double-sweep retry.');
        }

        return self::SUCCESS;
    }
}
