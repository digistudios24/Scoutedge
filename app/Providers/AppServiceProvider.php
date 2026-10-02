<?php

namespace App\Providers;

use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->ensureLivewireAssetsPublished();
    }

    /**
     * Hostinger's Apache serves Livewire's dynamic asset route
     * (/livewire/livewire.min.js) inconsistently — every few deploys
     * the file ends up 404-ing and the whole app breaks (forms POST
     * natively to GET-only URLs → 405, sport toggles silently fail,
     * lazy placeholders stay stuck). The reliable fix is to make
     * Livewire's JS live on disk as a real static file Apache serves
     * directly.
     *
     * This boot hook keeps that file present without a manual
     * `php artisan vendor:publish --tag=livewire:assets --force`
     * on every deploy:
     *
     *   · First HTTP request after a cold deploy: file doesn't exist
     *     at public/livewire/livewire.min.js → copy from vendor.
     *   · Every subsequent request: file-exists check short-circuits
     *     in microseconds. Zero overhead.
     *
     * Skipped on CLI so artisan commands don't trip over web-root
     * writes. Any file-system exception (readonly disk, missing
     * vendor dir) is swallowed — the file-not-there case is already
     * the broken state, we're not making it worse.
     */
    private function ensureLivewireAssetsPublished(): void
    {
        if ($this->app->runningInConsole()) {
            return;
        }

        $target = public_path('livewire/livewire.min.js');
        if (File::exists($target)) {
            return;
        }

        $source = base_path('vendor/livewire/livewire/dist/livewire.min.js');
        if (! File::exists($source)) {
            return;
        }

        try {
            File::ensureDirectoryExists(dirname($target));
            File::copy($source, $target);

            // Also copy the source map so DevTools stays happy.
            $srcMap = base_path('vendor/livewire/livewire/dist/livewire.min.js.map');
            if (File::exists($srcMap)) {
                File::copy($srcMap, public_path('livewire/livewire.min.js.map'));
            }
        } catch (\Throwable $e) {
            // Can't recover from a filesystem failure in a boot hook —
            // the ensuing 405 will catch the user's attention and the
            // operator can republish manually.
            report($e);
        }
    }
}
