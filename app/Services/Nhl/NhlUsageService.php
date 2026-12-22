<?php

declare(strict_types=1);

namespace App\Services\Nhl;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recent ice time per skater from the NHL stats API's per-game
 * time-on-ice report: total TOI and power-play TOI for each of his
 * last five games inside a 12-day window.
 *
 * Minutes are the coach's current opinion of a player, so a jump or drop
 * against his season average flags promotions and demotions before the
 * season numbers catch up.
 *
 * The report pages at 100 rows, so each finished date (~350 rows) is
 * fetched once and cached for a week. Fail-soft: missing dates just
 * shrink the sample.
 */
final class NhlUsageService
{
    private const URL = 'https://api.nhle.com/stats/rest/en/skater/timeonice';

    private const WINDOW_DAYS = 12;

    private const PAGE = 100;

    private const DATE_TTL = 604800;

    /** @var array<string, array<int, array{games:int, toi:float, pp:float}>> */
    private array $memo = [];

    /**
     * @return array{games:int, toi:float, pp:float}|null  per-game seconds
     */
    public function recent(int $nhlId, CarbonImmutable $asOf): ?array
    {
        return $this->window($asOf)[$nhlId] ?? null;
    }

    /**
     * @return array<int, array{games:int, toi:float, pp:float}>
     */
    private function window(CarbonImmutable $asOf): array
    {
        $key = $asOf->toDateString();
        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $rowsByPlayer = [];
        for ($i = 1; $i <= self::WINDOW_DAYS; $i++) {
            $date = $asOf->subDays($i)->toDateString();
            foreach ($this->rowsForDate($date) as $row) {
                $rowsByPlayer[$row[0]][] = [$date, $row[1], $row[2]];
            }
        }

        $out = [];
        foreach ($rowsByPlayer as $id => $games) {
            usort($games, static fn ($a, $b) => strcmp($b[0], $a[0]));
            $last = array_slice($games, 0, 5);
            $n = count($last);
            $out[$id] = [
                'games' => $n,
                'toi'   => round(array_sum(array_column($last, 1)) / $n, 1),
                'pp'    => round(array_sum(array_column($last, 2)) / $n, 1),
            ];
        }

        return $this->memo[$key] = $out;
    }

    /**
     * Every skater-game on one date as [playerId, toiSeconds, ppSeconds].
     *
     * @return array<int, array{0:int, 1:int, 2:int}>
     */
    private function rowsForDate(string $date): array
    {
        $key = CacheSchema::key('nhl.toi_by_date', $date);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $first = $this->page($date, 0);
            if (! $first->successful()) {
                return [];
            }
            $total = (int) $first->json('total');
            $rows = $this->extract($first->json('data') ?? []);

            if ($total > self::PAGE) {
                $starts = range(self::PAGE, $total - 1, self::PAGE);
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($start) => $this->request($pool->as("s{$start}"), $date, $start),
                    $starts,
                ));
                foreach ($starts as $start) {
                    $resp = $responses["s{$start}"] ?? null;
                    if (! $resp instanceof Response || ! $resp->successful()) {
                        return []; // partial day would skew averages; retry next build
                    }
                    array_push($rows, ...$this->extract($resp->json('data') ?? []));
                }
            }
        } catch (Throwable $e) {
            Log::info('NhlUsageService: fetch failed', ['date' => $date, 'error' => $e->getMessage()]);
            return [];
        }

        // Yesterday's late games may still be running when the overnight
        // warm fires, so only finished-for-sure dates get the long TTL.
        $recent = $date >= CarbonImmutable::now(config('app.timezone'))->subDays(2)->toDateString();
        Cache::put($key, $rows, $recent ? 10800 : self::DATE_TTL);

        return $rows;
    }

    private function page(string $date, int $start): Response
    {
        return $this->request(Http::getFacadeRoot(), $date, $start);
    }

    private function request(mixed $client, string $date, int $start): mixed
    {
        return $client->timeout(10)->acceptJson()->get(self::URL, [
            'isAggregate'    => 'false',
            'isGame'         => 'true',
            'start'          => $start,
            'limit'          => self::PAGE,
            'sort'           => '[{"property":"gameDate","direction":"DESC"},{"property":"playerId","direction":"ASC"}]',
            'factCayenneExp' => 'gamesPlayed>=1',
            'cayenneExp'     => "gameDate<=\"{$date} 23:59:59\" and gameDate>=\"{$date}\" and gameTypeId=2",
        ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $data
     * @return array<int, array{0:int, 1:int, 2:int}>
     */
    private function extract(array $data): array
    {
        $out = [];
        foreach ($data as $r) {
            $id = (int) ($r['playerId'] ?? 0);
            if ($id > 0) {
                $out[] = [$id, (int) ($r['timeOnIce'] ?? 0), (int) ($r['ppTimeOnIce'] ?? 0)];
            }
        }
        return $out;
    }
}
