<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * ARCHITECTURE.md §5 — process-level health probe. Cheap enough to poll
 * every minute; returns HTTP 200 with per-dependency status, or HTTP 503
 * if any dependency is down. No secrets, no PII in the payload.
 */
class HealthController
{
    public function __invoke(): JsonResponse
    {
        $db = $this->checkDb();
        $cache = $this->checkCache();

        $ok = $db === 'ok' && $cache === 'ok';

        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'db' => $db,
            'cache' => $cache,
            'time' => now()->toIso8601String(),
        ], $ok ? 200 : 503);
    }

    private function checkDb(): string
    {
        try {
            DB::connection()->getPdo()->query('SELECT 1');
            return 'ok';
        } catch (Throwable $e) {
            return 'down';
        }
    }

    private function checkCache(): string
    {
        try {
            $key = 'health:probe';
            Cache::put($key, '1', 5);
            return Cache::get($key) === '1' ? 'ok' : 'down';
        } catch (Throwable $e) {
            return 'down';
        }
    }
}
