<?php

declare(strict_types=1);

namespace App\Services\Learning;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Who played and who hit, per sport and date, for grading logged picks.
 *
 *   NHL  goals            (api-web.nhle.com box scores)
 *   NFL  rush/rec/return TDs (ESPN box score)
 *   NBA  the game's first basket (ESPN play-by-play)
 *   MLB  home runs        (MLB StatsAPI box scores)
 *
 * Returns ['played' => [id => true], 'hits' => [id => count]] keyed by the
 * same player id the slate carries (nhl_id / espn_id / nba_id / mlb_id),
 * or null while any game on the date is unfinished or a feed is down, so
 * the caller retries on the next run instead of grading half a slate.
 */
final class PlayerResultsService
{
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';
    private const TIMEOUT = 15;

    /** @return array{played: array<int, bool>, hits: array<int, int>}|null */
    public function forDate(string $sport, string $date): ?array
    {
        try {
            return match (strtolower($sport)) {
                'nhl'   => $this->nhl($date),
                'nfl'   => $this->espn('football/nfl', $date, fn (array $s) => $this->nflBox($s)),
                'nba'   => $this->espn('basketball/nba', $date, fn (array $s) => $this->nbaBox($s)),
                'mlb'   => $this->mlb($date),
                default => null,
            };
        } catch (Throwable $e) {
            report($e);
            return null;
        }
    }

    private function nhl(string $date): ?array
    {
        $games = $this->get('https://api-web.nhle.com/v1/score/'.$date)['games'] ?? null;
        if (! is_array($games)) {
            return null;
        }
        $played = $hits = [];
        foreach ($games as $g) {
            if ((int) ($g['gameType'] ?? 0) !== 2) {
                continue;
            }
            if (! in_array($g['gameState'] ?? '', ['OFF', 'FINAL'], true)) {
                return null;
            }
            $b = $this->get('https://api-web.nhle.com/v1/gamecenter/'.$g['id'].'/boxscore');
            if ($b === null) {
                return null;
            }
            foreach (['awayTeam', 'homeTeam'] as $side) {
                $stats = $b['playerByGameStats'][$side] ?? [];
                foreach (array_merge($stats['forwards'] ?? [], $stats['defense'] ?? []) as $p) {
                    $pid = (int) ($p['playerId'] ?? 0);
                    if ($pid > 0) {
                        $played[$pid] = true;
                        $hits[$pid] = ($hits[$pid] ?? 0) + (int) ($p['goals'] ?? 0);
                    }
                }
            }
        }
        return $played === [] ? null : ['played' => $played, 'hits' => $hits];
    }

    /**
     * @param  callable(array): array{played: array<int,bool>, hits: array<int,int>}  $box
     */
    private function espn(string $league, string $date, callable $box): ?array
    {
        $base = 'https://site.web.api.espn.com/apis/site/v2/sports/'.$league;
        $events = $this->get($base.'/scoreboard', ['dates' => str_replace('-', '', $date)])['events'] ?? null;
        if (! is_array($events) || $events === []) {
            return null;
        }
        $played = $hits = [];
        foreach ($events as $e) {
            $state = $e['status']['type']['state'] ?? '';
            if ($state === 'pre' && ($e['status']['type']['name'] ?? '') === 'STATUS_POSTPONED') {
                continue;
            }
            if ($state !== 'post') {
                return null;
            }
            $summary = $this->get($base.'/summary', ['event' => $e['id']]);
            if ($summary === null) {
                return null;
            }
            $r = $box($summary);
            $played += $r['played'];
            foreach ($r['hits'] as $id => $n) {
                $hits[$id] = ($hits[$id] ?? 0) + $n;
            }
        }
        return $played === [] ? null : ['played' => $played, 'hits' => $hits];
    }

    /** Anyone in a box-score group played; rushing, receiving and return TDs settle the prop. */
    private function nflBox(array $summary): array
    {
        $played = $hits = [];
        foreach ((array) ($summary['boxscore']['players'] ?? []) as $team) {
            foreach ((array) ($team['statistics'] ?? []) as $group) {
                $keys = (array) ($group['keys'] ?? []);
                $col = null;
                foreach (['rushingTouchdowns', 'receivingTouchdowns', 'kickReturnTouchdowns', 'puntReturnTouchdowns'] as $k) {
                    $i = array_search($k, $keys, true);
                    if ($i !== false) {
                        $col = $i;
                        break;
                    }
                }
                foreach ((array) ($group['athletes'] ?? []) as $row) {
                    $id = (int) ($row['athlete']['id'] ?? 0);
                    if ($id <= 0) {
                        continue;
                    }
                    $played[$id] = true;
                    if ($col !== null) {
                        $hits[$id] = ($hits[$id] ?? 0) + (int) ($row['stats'][$col] ?? 0);
                    }
                }
            }
        }
        return ['played' => $played, 'hits' => $hits];
    }

    /** Played = logged minutes; the hit is the game's first made basket. */
    private function nbaBox(array $summary): array
    {
        $played = $hits = [];
        foreach ((array) ($summary['boxscore']['players'] ?? []) as $team) {
            $group = $team['statistics'][0] ?? [];
            $minCol = array_search('minutes', (array) ($group['keys'] ?? []), true);
            foreach ((array) ($group['athletes'] ?? []) as $row) {
                $id = (int) ($row['athlete']['id'] ?? 0);
                $mins = $minCol === false ? 0 : (int) ($row['stats'][$minCol] ?? 0);
                if ($id > 0 && ! ($row['didNotPlay'] ?? false) && $mins > 0) {
                    $played[$id] = true;
                }
            }
        }
        foreach ((array) ($summary['plays'] ?? []) as $play) {
            if ((int) ($play['scoreValue'] ?? 0) > 0) {
                $id = (int) ($play['participants'][0]['athlete']['id'] ?? $play['athletesInvolved'][0]['id'] ?? 0);
                if ($id > 0) {
                    $hits[$id] = 1;
                }
                break;
            }
        }
        return ['played' => $played, 'hits' => $hits];
    }

    private function mlb(string $date): ?array
    {
        $dates = $this->get('https://statsapi.mlb.com/api/v1/schedule', ['sportId' => 1, 'date' => $date])['dates'] ?? null;
        $games = $dates[0]['games'] ?? null;
        if (! is_array($games) || $games === []) {
            return null;
        }
        $played = $hits = [];
        foreach ($games as $g) {
            $state = $g['status']['abstractGameState'] ?? '';
            if (($g['status']['detailedState'] ?? '') === 'Postponed') {
                continue;
            }
            if ($state !== 'Final') {
                return null;
            }
            $b = $this->get('https://statsapi.mlb.com/api/v1/game/'.$g['gamePk'].'/boxscore');
            if ($b === null) {
                return null;
            }
            foreach (['away', 'home'] as $side) {
                foreach ((array) ($b['teams'][$side]['players'] ?? []) as $p) {
                    $bat = $p['stats']['batting'] ?? [];
                    $id = (int) ($p['person']['id'] ?? 0);
                    if ($id > 0 && (int) ($bat['plateAppearances'] ?? 0) > 0) {
                        $played[$id] = true;
                        $hits[$id] = ($hits[$id] ?? 0) + (int) ($bat['homeRuns'] ?? 0);
                    }
                }
            }
        }
        return $played === [] ? null : ['played' => $played, 'hits' => $hits];
    }

    private function get(string $url, array $query = []): ?array
    {
        $r = Http::timeout(self::TIMEOUT)->withHeaders(['User-Agent' => self::UA])->acceptJson()->get($url, $query);
        return $r->successful() && is_array($r->json()) ? $r->json() : null;
    }
}
