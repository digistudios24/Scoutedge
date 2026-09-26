<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * MlbActiveRosterService — pulls the CURRENT 26-man active roster for a team.
 *
 * public/players/mlb.json is the full 40-man roster (auto-synced daily by
 * players:sync). That JSON includes players on the 7-day IL, 10-day IL,
 * 60-day IL, and paternity/bereavement lists — none of whom will play today.
 * TodaySlateService uses this service to intersect the roster JSON with the
 * live 26-man before scoring, so injured / optioned-out players never surface
 * on the slate.
 *
 * Cache TTL is 1 hour — call-ups and IL activations happen daily but rarely
 * mid-game. A fresh sync happens automatically the first time the /today
 * slate rebuilds after the cache expires. Failure returns an empty array,
 * which the caller treats as "no filter available, show every hitter" so a
 * transient StatsAPI error doesn't blank the slate.
 */
class MlbActiveRosterService
{
    private const MLB_BASE = 'https://statsapi.mlb.com/api/v1';

    private const CACHE_TTL_SECONDS = 3600; // 1h — daily transactions are frequent enough

    private const HTTP_TIMEOUT_SECONDS = 8;

    /**
     * Team code → MLB StatsAPI team id. Matches App\Support\MlbAssets; kept
     * inline here so this service has zero coupling to the assets helper.
     */
    private const TEAM_IDS = [
        'AZ' => 109, 'ATL' => 144, 'BAL' => 110, 'BOS' => 111, 'CHC' => 112,
        'CWS' => 145, 'CIN' => 113, 'CLE' => 114, 'COL' => 115, 'DET' => 116,
        'HOU' => 117, 'KC' => 118, 'LAA' => 108, 'LAD' => 119, 'MIA' => 146,
        'MIL' => 158, 'MIN' => 142, 'NYM' => 121, 'NYY' => 147, 'ATH' => 133,
        'PHI' => 143, 'PIT' => 134, 'SD' => 135, 'SF' => 137, 'SEA' => 136,
        'STL' => 138, 'TB' => 139, 'TEX' => 140, 'TOR' => 141, 'WSH' => 120,
    ];

    /**
     * MLB person IDs currently on the 26-man active roster for this team.
     * IL / optioned / DFA'd players are EXCLUDED.
     *
     * @return array<int>  Empty on failure or unknown team code.
     */
    public function getActiveMlbIds(string $teamCode): array
    {
        $teamId = self::TEAM_IDS[strtoupper($teamCode)] ?? null;
        if ($teamId === null) {
            return [];
        }

        return Cache::remember(
            "mlb.active_roster.{$teamCode}",
            self::CACHE_TTL_SECONDS,
            fn (): array => $this->fetch($teamId)
        );
    }

    /**
     * @return array<int>
     */
    private function fetch(int $teamId): array
    {
        try {
            $response = Http::timeout(self::HTTP_TIMEOUT_SECONDS)
                ->get(self::MLB_BASE."/teams/{$teamId}/roster", [
                    'rosterType' => 'active',
                ]);

            if (! $response->successful()) {
                return [];
            }

            $roster = $response->json('roster');
            if (! is_array($roster)) {
                return [];
            }

            $ids = [];
            foreach ($roster as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $id = $entry['person']['id'] ?? null;
                if (is_numeric($id) && (int) $id > 0) {
                    $ids[] = (int) $id;
                }
            }

            return $ids;
        } catch (Throwable $e) {
            Log::warning('MlbActiveRosterService: roster fetch failed', [
                'team_id' => $teamId,
                'error'   => $e->getMessage(),
            ]);
            return [];
        }
    }
}
