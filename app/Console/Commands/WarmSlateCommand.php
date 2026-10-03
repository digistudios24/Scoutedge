<?php

namespace App\Console\Commands;

use App\Services\NbaTodaySlate\NbaTodaySlateService;
use App\Services\NflTodaySlate\NflTodaySlateService;
use App\Services\NhlTodaySlate\NhlTodaySlateService;
use App\Services\TodaySlate\TodaySlateService;
use Illuminate\Console\Command;
use Throwable;

/**
 * slate:warm — nightly cache-warmer for /today.
 *
 * TodaySlateService::slateFor() / NflTodaySlateService::slateFor() memoize
 * the whole slate for 30 minutes per date. Left cold, the first owner visit
 * of the day pays for every StatsAPI / ESPN / weather / roster hit —
 * several seconds of blocking work behind the Livewire response.
 *
 * The Laravel scheduler fires this command at 08:00 America/New_York:
 *   · MLB — daily
 *   · NFL — Thursday and Sunday (see routes/console.php)
 *
 * Best-effort by design: any throw is reported and returns FAILURE so the
 * scheduler surfaces the miss, but a cold cache is not a page-breaking
 * condition — the slate service still renders on-demand.
 */
class WarmSlateCommand extends Command
{
    protected $signature = 'slate:warm {--sport=mlb}';

    protected $description = 'Pre-fetches today\'s slate so /today loads instantly for the first user visit of the day.';

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $this->info("Warming {$sport} slate for ".now()->toDateString());

        $start = microtime(true);

        try {
            // Resolve the target slate service lazily so a broken MLB
            // dependency graph doesn't sink an NFL warm (and vice versa).
            $result = match ($sport) {
                'nba'   => app(NbaTodaySlateService::class)->slateFor(),
                'nfl'   => app(NflTodaySlateService::class)->slateFor(),
                'nhl'   => app(NhlTodaySlateService::class)->slateFor(),
                default => app(TodaySlateService::class)->slateFor(),
            };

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
