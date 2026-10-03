<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * One command to run after every `git pull` on the server. Bundles the
 * deploy sequence so there's no "did I forget config:cache?" moment:
 *
 *   1. Publish Livewire assets (forces a fresh copy — belt + braces vs
 *      the AppServiceProvider boot hook that auto-copies on first HTTP
 *      request).
 *   2. optimize:clear — nukes every compiled cache (config, routes,
 *      views, events).
 *   3. config:cache + view:cache — rebuild the perf-sensitive ones.
 *   4. slate:warm MLB + NFL — pre-populates the slate caches so the
 *      first browser visit after deploy is a cache hit, not a 60-second
 *      cold fetch that nginx times out as a 504.
 *
 * Idempotent — running it twice does the same work twice, no bad state.
 * Each step is wrapped so one failure doesn't abort the rest.
 */
class PostDeployCommand extends Command
{
    protected $signature = 'app:post-deploy';

    protected $description = 'Full post-deploy sequence: Livewire assets + clear/rebuild caches + warm slates.';

    public function handle(): int
    {
        $this->line('→ migrate --force (idempotent; no-op when nothing pending)');
        $this->safeCall('migrate', ['--force' => true]);

        $this->line('→ publish Livewire assets');
        $this->safeCall('vendor:publish', ['--tag' => 'livewire:assets', '--force' => true]);

        $this->line('→ optimize:clear');
        $this->safeCall('optimize:clear');

        $this->line('→ config:cache');
        $this->safeCall('config:cache');

        $this->line('→ view:cache');
        $this->safeCall('view:cache');

        $this->line('→ slate:warm (MLB)');
        $this->safeCall('slate:warm');

        $this->line('→ slate:warm (NFL)');
        $this->safeCall('slate:warm', ['--sport' => 'nfl']);

        $this->line('→ slate:warm (NHL)');
        $this->safeCall('slate:warm', ['--sport' => 'nhl']);

        $this->line('→ slate:warm (NBA)');
        $this->safeCall('slate:warm', ['--sport' => 'nba']);

        $this->info('Post-deploy sequence complete.');
        return self::SUCCESS;
    }

    private function safeCall(string $command, array $args = []): void
    {
        try {
            $this->call($command, $args);
        } catch (\Throwable $e) {
            $this->warn("   {$command} failed: ".$e->getMessage());
            report($e);
        }
    }
}
