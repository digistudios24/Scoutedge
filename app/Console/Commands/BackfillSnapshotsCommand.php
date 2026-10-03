<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * slate:backfill — retroactively fills slate_snapshots for the last N
 * days so /yesterday and /stats have real signal on first visit
 * instead of waiting a week for the natural nightly cadence to
 * populate them.
 *
 * Delegates to slate:snapshot + slate:grade under the hood — this is
 * a batch wrapper, not a re-implementation. Snapshots for a past
 * date are built from the CURRENT scoring model applied to the
 * historical schedule (StatsAPI + ESPN both expose past dates), so
 * the podium isn't necessarily what was ORIGINALLY shown but is a
 * defensible retrospective — "here's how today's engine would have
 * ranked that day." Grades against real HR / TD outcomes, which are
 * ground truth regardless.
 *
 * Idempotent: the underlying commands upsert on (date, sport, rank)
 * so running this twice is a no-op refresh.
 */
class BackfillSnapshotsCommand extends Command
{
    protected $signature = 'slate:backfill '
        .'{--sport=mlb : mlb, nfl, or nhl} '
        .'{--days=7 : number of past days to backfill (inclusive of yesterday, excluding today)}';

    protected $description = 'Retroactively snapshot + grade the last N days so /yesterday and /stats have real data immediately.';

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $days  = max(1, min(30, (int) $this->option('days')));
        $tz    = config('app.timezone');

        $this->info("Backfilling {$sport} snapshots for the last {$days} days");

        $ok = 0;
        $skipped = 0;
        for ($i = 1; $i <= $days; $i++) {
            $date = CarbonImmutable::now($tz)->subDays($i)->toDateString();

            try {
                $this->line("→ {$date} · snapshot");
                $snapCode = $this->call('slate:snapshot', [
                    '--sport' => $sport,
                    '--date'  => $date,
                ]);

                if ($snapCode !== self::SUCCESS) {
                    $this->warn("  snapshot returned exit {$snapCode}, skipping grade");
                    $skipped++;
                    continue;
                }

                $this->line("→ {$date} · grade");
                $this->call('slate:grade', [
                    '--sport' => $sport,
                    '--date'  => $date,
                ]);

                $ok++;
            } catch (Throwable $e) {
                $this->error("  {$date} failed: ".$e->getMessage());
                report($e);
                $skipped++;
            }
        }

        $this->info("Done. {$ok} days processed, {$skipped} skipped.");
        return self::SUCCESS;
    }
}
