<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SlateSnapshot;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * slate:grade — checks yesterday's snapshotted picks against the actual
 * box scores and flips the `hit` column true/false. This is the loop
 * that turns the /today podium into a track record.
 *
 * MLB: hits MLB StatsAPI /stats?stats=byDateRange for the target date;
 *      any snapshot whose player_id shows homeRuns > 0 = hit.
 *
 * NFL: for every unique game on the snapshot day, hits ESPN's
 *      /summary?event={id} scoringPlays and collects every athlete
 *      credited with a rushing/receiving TD. Snapshot hit = true if
 *      player_id appears in that set. Because our snapshot doesn't
 *      currently carry the ESPN event_id per pick, this command
 *      falls back to the daily scoreboard and unions ALL games'
 *      scoring athletes for the date, which is still correct — we
 *      only care whether the specific athlete scored on the slate.
 *
 * Idempotent: reruns overwrite the same rows. Best-effort: any HTTP
 * failure logs + skips that source without stopping the whole grade.
 */
class GradeSlateCommand extends Command
{
    protected $signature = 'slate:grade {--sport=mlb} {--date=}';

    protected $description = 'Grades yesterday\'s snapshotted picks against real box-score results.';

    private const MLB_STATS_URL = 'https://statsapi.mlb.com/api/v1/stats';

    private const NFL_SCOREBOARD_URL = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/scoreboard';

    private const BROWSER_UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const NFL_SUMMARY_URL = 'https://site.web.api.espn.com/apis/site/v2/sports/football/nfl/summary';

    private const NBA_SCOREBOARD_URL = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/scoreboard';

    private const NBA_SUMMARY_URL = 'https://site.api.espn.com/apis/site/v2/sports/basketball/nba/summary';

    private const TIMEOUT_SECONDS = 10;

    public function handle(): int
    {
        $sport = strtolower((string) $this->option('sport'));
        $dateOpt = (string) ($this->option('date') ?? '');
        $target = $dateOpt !== ''
            ? CarbonImmutable::parse($dateOpt)
            : CarbonImmutable::now(config('app.timezone'))->subDay();

        $dateStr = $target->toDateString();
        $this->info("Grading {$sport} slate for {$dateStr}");

        $rows = SlateSnapshot::query()
            ->where('date', $dateStr)
            ->where('sport', $sport)
            ->get();

        if ($rows->isEmpty()) {
            $this->warn("No snapshots found for {$sport} on {$dateStr}.");
            return self::SUCCESS;
        }

        try {
            $resultMap = match ($sport) {
                'nba'   => $this->fetchNbaFirstBasketSet($target),
                'nfl'   => $this->fetchNflTdSet($target),
                'nhl'   => $this->fetchNhlGoalSet($target),
                default => $this->fetchMlbHrMap($target),
            };
        } catch (Throwable $e) {
            $this->error('Grade lookup failed: '.$e->getMessage());
            report($e);
            return self::FAILURE;
        }

        $hits = 0;
        foreach ($rows as $row) {
            $pid = (int) ($row->player_id ?? 0);
            if ($pid <= 0) {
                continue;
            }

            $hit = isset($resultMap[$pid]);
            $row->hit = $hit;
            $row->extra_json = $resultMap[$pid] ?? null;
            $row->graded_at = now();
            $row->save();

            if ($hit) {
                $hits++;
            }
        }

        $total = $rows->count();
        $rate = $total > 0 ? round($hits / $total * 100.0, 1) : 0.0;
        $this->info("Graded {$total} picks · {$hits} hit · {$rate}% strike rate.");

        return self::SUCCESS;
    }

    /**
     * @return array<int, array<string, mixed>> mlbId → stat-line summary
     */
    private function fetchMlbHrMap(CarbonImmutable $date): array
    {
        $response = Http::timeout(self::TIMEOUT_SECONDS)
            ->acceptJson()
            ->get(self::MLB_STATS_URL, [
                'stats'     => 'byDateRange',
                'startDate' => $date->toDateString(),
                'endDate'   => $date->toDateString(),
                'group'     => 'hitting',
                'sortStat'  => 'homeRuns',
                'order'     => 'desc',
                'limit'     => 200,
                'sportId'   => 1,
            ]);

        if (! $response->successful()) {
            return [];
        }

        $splits = $response->json('stats.0.splits');
        if (! is_array($splits)) {
            return [];
        }

        $out = [];
        foreach ($splits as $s) {
            $hr = (int) ($s['stat']['homeRuns'] ?? 0);
            if ($hr <= 0) {
                continue;
            }
            $pid = (int) ($s['player']['id'] ?? 0);
            if ($pid <= 0) {
                continue;
            }
            $out[$pid] = [
                'hr'   => $hr,
                'rbi'  => (int) ($s['stat']['rbi'] ?? 0),
                'hits' => (int) ($s['stat']['hits'] ?? 0),
                'ab'   => (int) ($s['stat']['atBats'] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Union every event on the target date's scoring athletes credited
     * with a rushing/receiving TD.
     *
     * @return array<int, array<string, mixed>> espnAthleteId → summary
     */
    /**
     * NHL goal scorers for the given date via api-web.nhle.com. Returns
     * nhlId → ['goals' => N, 'name' => string]. Any goal scored (not
     * assist, not shot) counts for the anytime-goal prop.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchNhlGoalSet(CarbonImmutable $date): array
    {
        try {
            $schedule = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get('https://api-web.nhle.com/v1/schedule/'.$date->toDateString());
        } catch (Throwable) {
            return [];
        }
        if (! $schedule->successful()) {
            return [];
        }
        $body = $schedule->json();
        if (! is_array($body)) {
            return [];
        }

        $gameIds = [];
        foreach ($body['gameWeek'] ?? [] as $day) {
            if (($day['date'] ?? null) !== $date->toDateString()) {
                continue;
            }
            foreach ($day['games'] ?? [] as $g) {
                if (! isset($g['id'])) continue;
                $gameIds[] = (int) $g['id'];
            }
            break;
        }

        $out = [];
        foreach ($gameIds as $gid) {
            try {
                $resp = Http::timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get('https://api-web.nhle.com/v1/gamecenter/'.$gid.'/boxscore');
            } catch (Throwable) {
                continue;
            }
            if (! $resp->successful()) {
                continue;
            }
            $box = $resp->json();
            if (! is_array($box)) {
                continue;
            }

            // Walk both teams' players; sum goals field.
            foreach (['awayTeam', 'homeTeam'] as $side) {
                $forwards = $box['playerByGameStats'][$side]['forwards'] ?? [];
                $defense  = $box['playerByGameStats'][$side]['defense']  ?? [];
                foreach (array_merge($forwards, $defense) as $p) {
                    $pid = (int) ($p['playerId'] ?? 0);
                    $g = (int) ($p['goals'] ?? 0);
                    if ($pid <= 0 || $g <= 0) {
                        continue;
                    }
                    if (isset($out[$pid])) {
                        $out[$pid]['goals'] += $g;
                    } else {
                        $out[$pid] = [
                            'goals' => $g,
                            'name'  => trim((string) ($p['name']['default'] ?? '')),
                        ];
                    }
                }
            }
        }

        return $out;
    }

    /**
     * NBA first-basket scorers for the given date. For each game on the
     * scoreboard, hit the gamecenter summary endpoint and walk the
     * play-by-play. The first play of type "ShootingPlay" / "Jump Shot"
     * / "Dunk" / "Layup" with a positive scoreValue is the first basket
     * — we take the first `athletesInvolved` entry as the scorer and
     * credit them. Only ONE scorer per game can hit (that's the market).
     *
     * @return array<int, array<string, mixed>>  espnAthleteId → summary
     */
    private function fetchNbaFirstBasketSet(CarbonImmutable $date): array
    {
        try {
            $scoreboard = Http::timeout(self::TIMEOUT_SECONDS)
                ->acceptJson()
                ->get(self::NBA_SCOREBOARD_URL, ['dates' => $date->format('Ymd')]);
        } catch (Throwable) {
            return [];
        }
        if (! $scoreboard->successful()) {
            return [];
        }
        $events = $scoreboard->json('events');
        if (! is_array($events)) {
            return [];
        }

        $out = [];
        foreach ($events as $event) {
            $eventId = $event['id'] ?? null;
            if (! is_numeric($eventId)) {
                continue;
            }

            try {
                $summary = Http::timeout(self::TIMEOUT_SECONDS)
                    ->acceptJson()
                    ->get(self::NBA_SUMMARY_URL, ['event' => (int) $eventId]);
            } catch (Throwable) {
                continue;
            }
            if (! $summary->successful()) {
                continue;
            }

            // ESPN NBA summary ships `plays` as a flat array; the first
            // one with scoreValue > 0 is the first scoring play. We stop
            // after one hit per game.
            $plays = $summary->json('plays');
            if (! is_array($plays)) {
                continue;
            }

            foreach ($plays as $play) {
                $scoreValue = $play['scoreValue'] ?? 0;
                if (! is_numeric($scoreValue) || (int) $scoreValue <= 0) {
                    continue;
                }
                // First scoring play found — credit the first athlete.
                $athletes = $play['athletesInvolved'] ?? $play['participants'] ?? [];
                if (! is_array($athletes) || $athletes === []) {
                    break;
                }
                $athlete = is_array($athletes[0]['athlete'] ?? null)
                    ? $athletes[0]['athlete']
                    : (is_array($athletes[0]) ? $athletes[0] : []);
                $aid = (int) ($athlete['id'] ?? 0);
                if ($aid <= 0) {
                    break;
                }
                $out[$aid] = [
                    'first_basket' => true,
                    'name'         => (string) ($athlete['displayName'] ?? ''),
                    'points'       => (int) $scoreValue,
                ];
                break; // one scorer per game
            }
        }

        return $out;
    }

    private function fetchNflTdSet(CarbonImmutable $date): array
    {
        $scoreboard = Http::timeout(self::TIMEOUT_SECONDS)
            ->withHeaders(['User-Agent' => self::BROWSER_UA])
            ->acceptJson()
            ->get(self::NFL_SCOREBOARD_URL, [
                'dates' => $date->format('Ymd'),
            ]);

        if (! $scoreboard->successful()) {
            return [];
        }

        $events = $scoreboard->json('events');
        if (! is_array($events)) {
            return [];
        }

        $out = [];
        foreach ($events as $event) {
            $eventId = $event['id'] ?? null;
            if (! is_numeric($eventId)) {
                continue;
            }

            try {
                $summary = Http::timeout(self::TIMEOUT_SECONDS)
                    ->withHeaders(['User-Agent' => self::BROWSER_UA])
                    ->acceptJson()
                    ->get(self::NFL_SUMMARY_URL, ['event' => (int) $eventId]);
            } catch (Throwable $e) {
                continue;
            }

            if (! $summary->successful()) {
                continue;
            }

            // ESPN's scoringPlays no longer carries participants, so credit
            // TDs from the box score: rushing, receiving and return TDs per
            // athlete (the plays that settle an anytime-TD prop).
            foreach ((array) $summary->json('boxscore.players') as $team) {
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
                    if ($col === null) {
                        continue;
                    }
                    foreach ((array) ($group['athletes'] ?? []) as $row) {
                        $aid = (int) ($row['athlete']['id'] ?? 0);
                        $tds = (int) ($row['stats'][$col] ?? 0);
                        if ($aid <= 0 || $tds <= 0) {
                            continue;
                        }
                        $out[$aid] ??= ['tds' => 0, 'name' => (string) ($row['athlete']['displayName'] ?? '')];
                        $out[$aid]['tds'] += $tds;
                    }
                }
            }
        }

        return $out;
    }
}
