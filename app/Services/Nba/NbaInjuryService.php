<?php

declare(strict_types=1);

namespace App\Services\Nba;

use App\Support\CacheSchema;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * League-wide NBA injury report from ESPN's public feed, keyed by ESPN
 * athlete id (the same id the NBA slate carries as nba_id). Cached 30
 * minutes. Fail-soft to an empty map: nobody filtered.
 */
final class NbaInjuryService
{
    private const URLS = [
        'https://site.web.api.espn.com/apis/site/v2/sports/basketball/nba/injuries',
        'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/injuries',
    ];

    private const USER_AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const TTL = 1800;

    /** Statuses that keep a player out of tonight's game. */
    public const OUT_STATUSES = ['Out', 'Suspended'];

    /** @var array<int, array{status:string, name:string, team:string}>|null */
    private ?array $memo = null;

    /** @return array<int, array{status:string, name:string, team:string}> */
    public function all(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }
        $key = CacheSchema::key('nba.injuries');
        $map = Cache::get($key);
        if (! is_array($map)) {
            $map = $this->fetch();
            Cache::put($key, $map, $map === null ? 300 : self::TTL);
            $map ??= [];
        }
        return $this->memo = $map;
    }

    public function statusFor(int $espnId): ?string
    {
        return $this->all()[$espnId]['status'] ?? null;
    }

    public function isOut(int $espnId): bool
    {
        return in_array($this->statusFor($espnId), self::OUT_STATUSES, true);
    }

    /** @return array<int, array{status:string, name:string, team:string}>|null null when every source failed */
    private function fetch(): ?array
    {
        foreach (self::URLS as $url) {
            try {
                $resp = Http::timeout(15)->withHeaders(['User-Agent' => self::USER_AGENT])->acceptJson()->get($url);
                $teams = $resp->successful() ? $resp->json('injuries') : null;
                if (! is_array($teams)) {
                    continue;
                }
                $out = [];
                foreach ($teams as $team) {
                    foreach ((array) ($team['injuries'] ?? []) as $row) {
                        $id = 0;
                        foreach ((array) ($row['athlete']['links'] ?? []) as $link) {
                            if (preg_match('#/id/(\d+)#', (string) ($link['href'] ?? ''), $m)) {
                                $id = (int) $m[1];
                                break;
                            }
                        }
                        if ($id > 0) {
                            $out[$id] = [
                                'status' => (string) ($row['status'] ?? ''),
                                'name'   => (string) ($row['athlete']['displayName'] ?? ''),
                                'team'   => strtoupper((string) ($row['athlete']['team']['abbreviation'] ?? '')),
                            ];
                        }
                    }
                }
                return $out;
            } catch (Throwable $e) {
                Log::info('NbaInjuryService: fetch failed', ['url' => $url, 'error' => $e->getMessage()]);
            }
        }
        Log::warning('NbaInjuryService: every injury source failed; nobody filtered');
        return null;
    }
}
