<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

/**
 * /health/cache — a tiny JSON endpoint that reports which caches are
 * warm, which are cold, and which deploy infrastructure landed cleanly.
 *
 * Point of this: the 504 Gateway Timeout you saw after a CacheSchema
 * bump happened because the slate cache was cold and the first browser
 * visit paid for the whole fetch (schedule + rosters + defenses + vegas
 * + weather + …). This endpoint lets you — or an uptime check — see
 * that state before a human does.
 *
 * Returns 200 regardless of warmth so monitoring systems don't flap on
 * normal cold-after-deploy windows. The body carries structured status
 * so a monitor can decide what to alarm on.
 */
class CacheHealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $tz = config('app.timezone');
        $today = CarbonImmutable::now($tz)->toDateString();

        $mlbKey = CacheSchema::key('today_slate.mlb', $today);
        $nflKey = CacheSchema::key('nfl.today_slate', $today);

        $mlbWarm = Cache::has($mlbKey);
        $nflWarm = Cache::has($nflKey);

        $livewireAsset = file_exists(public_path('livewire/livewire.min.js'));

        return response()->json([
            'ok'              => true,
            'checked_at'      => CarbonImmutable::now($tz)->toIso8601String(),
            'timezone'        => $tz,
            'date'            => $today,
            'cache_schema'    => CacheSchema::VERSION,
            'slate'           => [
                'mlb_warm' => $mlbWarm,
                'nfl_warm' => $nflWarm,
            ],
            'assets'          => [
                'livewire_js_on_disk' => $livewireAsset,
            ],
            'warnings'        => array_values(array_filter([
                $mlbWarm       ? null : 'MLB slate cache COLD — next /today MLB load will cold-fetch',
                $nflWarm       ? null : 'NFL slate cache COLD — next /today NFL load will cold-fetch',
                $livewireAsset ? null : 'Livewire JS not on disk — app will 405 on form submits',
            ])),
        ]);
    }
}
