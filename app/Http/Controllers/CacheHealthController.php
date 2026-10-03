<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * /health/cache — owner-gated JSON reporting which caches are warm and
 * which deploy infrastructure landed cleanly. Lets the operator spot
 * cold-cache situations before a user hits a 60-second cold fetch that
 * nginx 504s on.
 *
 * Returns 200 regardless of warmth so monitoring systems don't flap on
 * normal cold-after-deploy windows. The body carries structured status
 * so a monitor can decide what to alarm on from the `warnings` array.
 */
class CacheHealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->toDateString();

        // Cache-key prefixes match what each slate service actually
        // writes. Earlier version used `nfl.today_slate` which no
        // service touches — that reported NFL cold even when it was
        // hot.
        $mlbKey = CacheSchema::key('today_slate.mlb', $today);
        $nflKey = CacheSchema::key('nfl.slate', $today);
        $nhlKey = CacheSchema::key('nhl.today_slate', $today);
        $nbaKey = CacheSchema::key('nba.today_slate', $today);

        $mlbWarm = Cache::has($mlbKey);
        $nflWarm = Cache::has($nflKey);
        $nhlWarm = Cache::has($nhlKey);
        $nbaWarm = Cache::has($nbaKey);

        $livewireAsset = file_exists(public_path('livewire/livewire.min.js'));

        return response()->json([
            'ok'              => true,
            'checked_at'      => CarbonImmutable::now($tz)->toIso8601String(),
            'timezone'        => $tz,
            'date'            => $today,
            'cache_schema'    => CacheSchema::VERSION,
            'slate'           => [
                'mlb_warm' => $mlbWarm,
                'nba_warm' => $nbaWarm,
                'nfl_warm' => $nflWarm,
                'nhl_warm' => $nhlWarm,
            ],
            'assets'          => [
                'livewire_js_on_disk' => $livewireAsset,
            ],
            'warnings'        => array_values(array_filter([
                $mlbWarm       ? null : 'MLB slate cache COLD — next /today MLB load will cold-fetch',
                $nbaWarm       ? null : 'NBA slate cache COLD — next /today NBA load will cold-fetch',
                $nflWarm       ? null : 'NFL slate cache COLD — next /today NFL load will cold-fetch',
                $nhlWarm       ? null : 'NHL slate cache COLD — next /today NHL load will cold-fetch',
                $livewireAsset ? null : 'Livewire JS not on disk — app will 405 on form submits',
            ])),
        ]);
    }
}
