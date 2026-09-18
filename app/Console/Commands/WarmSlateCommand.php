<?php

namespace App\Console\Commands;

use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Console\Command;
use Throwable;

/**
 * slate:warm — nightly cache-warmer for /today.
 *
 * TodaySlateService::slateFor() memoizes the whole slate (schedule + pitcher
 * stats + weather + batter profiles) in the cache for 30 minutes per date.
 * Left cold, the first owner visit of the day pays for every StatsAPI /
 * weather / roster hit — several seconds of blocking work behind the
 * Livewire response.
 *
 * This command is fired by the Laravel scheduler at 08:00 America/New_York
 * (see bootstrap/app.php ->withSchedule). At that point the day's schedule
 * and probable-pitcher assignments are stable, so pre-fetching the slate
 * primes the cache before the owner opens the page. The first real visit is
 * a straight cache hit.
 *
 * Best-effort by design: any throw is reported and returns FAILURE so the
 * scheduler surfaces the miss, but a cold cache is not a page-breaking
 * condition — TodaySlateService still renders on-demand.
 */
class WarmSlateCommand extends Command
{
    protected $signature = 'slate:warm {--sport=mlb}';

    protected $description = 'Pre-fetches today\'s slate so /today loads instantly for the first user visit of the day.';

    public function handle(TodaySlateService $slate): int
    {
        $sport = (string) $this->option('sport');
        $this->info("Warming {$sport} slate for ".now()->toDateString());

        $start = microtime(true);

        try {
            $result = $slate->slateFor();
            $count = is_array($result) ? count($result) : 0;
            $elapsed = (int) round((microtime(true) - $start) * 1000);
            $this->info("Warmed {$count} games in {$elapsed}ms.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Warm failed: '.$e->getMessage());
            report($e);

            return self::FAILURE;
        }
    }
}
