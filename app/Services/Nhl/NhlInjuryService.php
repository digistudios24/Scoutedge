<?php

declare(strict_types=1);

namespace App\Services\Nhl;

use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * League-wide NHL injury report from ESPN's public feed, keyed by
 * team + normalized name (ESPN and NHL use different player ids).
 * Cached 30 minutes. Fail-soft to an empty map: nobody filtered.
 */
final class NhlInjuryService
{
    private const URL = 'https://site.api.espn.com/apis/site/v2/sports/hockey/nhl/injuries';

    private const TTL = 1800;

    /** ESPN team code → NHL API team code where they differ. */
    private const TEAM_MAP = ['LA' => 'LAK', 'NJ' => 'NJD', 'SJ' => 'SJS', 'TB' => 'TBL'];

    /** Statuses that keep a player out of tonight's game. */
    public const OUT_STATUSES = ['Out', 'Injured Reserve', 'Suspended'];

    /** @var array<string, array{status:string, comment:string}>|null */
    private ?array $memo = null;

    /**
     * @return array{status:string, comment:string}|null
     */
    public function statusFor(string $team, string $name): ?array
    {
        return $this->map()[self::key($team, $name)] ?? null;
    }

    public function isOut(string $team, string $name): bool
    {
        return in_array($this->statusFor($team, $name)['status'] ?? null, self::OUT_STATUSES, true);
    }

    /**
     * @return array<string, array{status:string, comment:string}>
     */
    private function map(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $key = CacheSchema::key('nhl.injuries');
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $this->memo = $cached;
        }

        $map = [];
        try {
            $response = Http::timeout(8)
                ->withUserAgent('Mozilla/5.0 (compatible; ScoutEdge/1.0)')
                ->acceptJson()
                ->get(self::URL);
            if (! $response->successful()) {
                return $this->memo = [];
            }
            foreach ($response->json('injuries') ?? [] as $team) {
                foreach ($team['injuries'] ?? [] as $row) {
                    $athlete = $row['athlete'] ?? [];
                    $code = strtoupper((string) ($athlete['team']['abbreviation'] ?? ''));
                    $name = (string) ($athlete['displayName'] ?? '');
                    if ($code === '' || $name === '') {
                        continue;
                    }
                    $map[self::key(self::TEAM_MAP[$code] ?? $code, $name)] = [
                        'status'  => (string) ($row['status'] ?? ''),
                        'comment' => (string) ($row['shortComment'] ?? ''),
                    ];
                }
            }
        } catch (Throwable $e) {
            Log::info('NhlInjuryService: fetch failed', ['error' => $e->getMessage()]);
            return $this->memo = [];
        }

        Cache::put($key, $map, self::TTL);

        return $this->memo = $map;
    }

    private static function key(string $team, string $name): string
    {
        return strtoupper($team).'|'.preg_replace('/[^a-z]/', '', strtolower(Str::ascii($name)));
    }
}
