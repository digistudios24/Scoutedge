<?php

declare(strict_types=1);

namespace App\Services;

use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * NhlRecentFormService — pulls a skater's last-5-games goals from
 * NHL StatsAPI so GoalScoreService can bump the score when a bat is
 * hot. Mirrors MlbRecentFormService + NflRecentFormService in shape.
 *
 * Data source: NHL player landing endpoint carries a `last5Games`
 * array; each entry has `goals`. We sum them.
 *
 * Cache: 12 hours per player. Game logs don't update intra-day; a
 * long TTL keeps the batched pool call lean on cold-slate warms.
 *
 * Fail-soft: HTTP failure / parse failure / missing field all return
 * null. The scorer treats null as "no recent-form bump", not an error.
 */
final class NhlRecentFormService
{
    private const PLAYER_URL = 'https://api-web.nhle.com/v1/player';
    private const TIMEOUT    = 6;
    private const CACHE_TTL  = 43200; // 12 hours

    /**
     * L5 goals for one skater. Null when the data isn't available.
     */
    public function last5Goals(int $nhlId): ?int
    {
        if ($nhlId <= 0) {
            return null;
        }

        $key = CacheSchema::key('nhl.recent.l5goals', $nhlId);
        return Cache::remember($key, self::CACHE_TTL, function () use ($nhlId) {
            try {
                $resp = Http::timeout(self::TIMEOUT)
                    ->acceptJson()
                    ->get(self::PLAYER_URL.'/'.$nhlId.'/landing');
            } catch (Throwable $e) {
                Log::info('NhlRecentFormService: HTTP failed', [
                    'nhl_id' => $nhlId,
                    'error'  => $e->getMessage(),
                ]);
                return null;
            }

            if (! $resp->successful()) {
                return null;
            }

            $body = $resp->json();
            if (! is_array($body)) {
                return null;
            }

            $last5 = $body['last5Games'] ?? null;
            if (! is_array($last5)) {
                return null;
            }

            $goals = 0;
            foreach ($last5 as $g) {
                if (! is_array($g)) {
                    continue;
                }
                $goals += (int) ($g['goals'] ?? 0);
            }

            return $goals;
        });
    }
}
