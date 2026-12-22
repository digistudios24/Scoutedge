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
    /** The web host answers from Hostinger; site.api.espn.com is the fallback. */
    private const URLS = [
        'https://site.web.api.espn.com/apis/site/v2/sports/hockey/nhl/injuries',
        'https://site.api.espn.com/apis/site/v2/sports/hockey/nhl/injuries',
    ];

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36';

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

        $teams = null;
        foreach (self::URLS as $url) {
            try {
                $response = Http::timeout(15)->withUserAgent(self::USER_AGENT)->acceptJson()->get($url);
                $teams = $response->successful() ? $response->json('injuries') : null;
            } catch (Throwable $e) {
                Log::warning('NhlInjuryService: fetch failed', ['url' => $url, 'error' => $e->getMessage()]);
            }
            if (is_array($teams) && $teams !== []) {
                break;
            }
            $teams = null;
        }
        if ($teams === null) {
            // Short negative cache so a dead feed doesn't stall every page
            // load on two timeouts; retried in five minutes.
            Log::warning('NhlInjuryService: no injury feed, nobody filtered');
            Cache::put($key, [], 300);
            return $this->memo = [];
        }

        $map = [];
        foreach ($teams as $team) {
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

        Cache::put($key, $map, self::TTL);

        return $this->memo = $map;
    }

    private static function key(string $team, string $name): string
    {
        return strtoupper($team).'|'.preg_replace('/[^a-z]/', '', strtolower(Str::ascii($name)));
    }
}
