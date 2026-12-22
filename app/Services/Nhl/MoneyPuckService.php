<?php

declare(strict_types=1);

namespace App\Services\Nhl;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Season-to-date shot-quality data from MoneyPuck's free public CSVs.
 *
 * The NHL API gives shots and goals but no shot location, so a point
 * shot and a slot shot look identical. MoneyPuck tags every unblocked
 * attempt with its expected-goal value and danger zone, which is what
 * actually predicts goals. Three files per season (skaters, goalies,
 * teams), each reduced to a compact per-id map and cached 12h.
 *
 * Fail-soft: any download or parse failure returns an empty map and the
 * scorer simply skips the advanced rows.
 */
final class MoneyPuckService
{
    private const BASE = 'https://moneypuck.com/moneypuck/playerData/seasonSummary';

    private const TIMEOUT = 20;

    private const TTL = 43200;

    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    /**
     * @return array<string, float|int>|null
     */
    public function skater(int $nhlId): ?array
    {
        return $this->dataset()['skaters'][$nhlId] ?? null;
    }

    /**
     * @return array<string, float|int>|null
     */
    public function goalie(int $nhlId): ?array
    {
        return $this->dataset()['goalies'][$nhlId] ?? null;
    }

    /**
     * @return array<string, float|int>|null
     */
    public function team(string $code): ?array
    {
        return $this->dataset()['teams'][strtoupper($code)] ?? null;
    }

    /**
     * @return array<string, float>
     */
    public function league(): array
    {
        return $this->dataset()['league'] ?? [];
    }

    /**
     * Season start year: the 2026-27 season is "2026". Before August we
     * are still in the previous season's books.
     */
    public static function seasonFor(CarbonImmutable $now): int
    {
        return $now->month >= 8 ? $now->year : $now->year - 1;
    }

    /**
     * @return array{skaters: array<int, array<string, float|int>>, goalies: array<int, array<string, float|int>>, teams: array<string, array<string, float|int>>, league: array<string, float>}
     */
    public function dataset(): array
    {
        $season = self::seasonFor(CarbonImmutable::now(config('app.timezone')));
        $key = CacheSchema::key('moneypuck.season', $season);

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $empty = ['skaters' => [], 'goalies' => [], 'teams' => [], 'league' => []];

        $cached = Cache::get($key);
        if (is_array($cached) && ($cached['skaters'] ?? []) !== []) {
            return $this->memo[$key] = $cached;
        }

        try {
            $built = $this->build($season);
        } catch (Throwable $e) {
            Log::warning('MoneyPuckService: build failed', ['season' => $season, 'error' => $e->getMessage()]);
            $built = $empty;
        }

        if ($built['skaters'] !== []) {
            Cache::put($key, $built, self::TTL);
        }

        return $this->memo[$key] = $built;
    }

    /**
     * @return array{skaters: array<int, array<string, float|int>>, goalies: array<int, array<string, float|int>>, teams: array<string, array<string, float|int>>, league: array<string, float>}
     */
    private function build(int $season): array
    {
        $goalies = $this->reduceGoalies($this->download("{$season}/regular/goalies.csv"));
        $teams   = $this->reduceTeams($this->download("{$season}/regular/teams.csv"));
        $skaters = $this->reduceSkaters($this->download("{$season}/regular/skaters.csv", [
            'playerId', 'situation', 'games_played', 'icetime', 'I_F_highDangerShots', 'I_F_xGoals',
            'I_F_goals', 'I_F_oZoneShiftStarts', 'I_F_dZoneShiftStarts',
        ]));

        return [
            'skaters' => $skaters,
            'goalies' => $goalies,
            'teams'   => $teams,
            'league'  => $this->leagueAverages($goalies, $teams),
        ];
    }

    /**
     * @param  array<int, string>  $columns  keep only these (all when empty)
     * @return array<int, array<string, string>>
     */
    private function download(string $path, array $columns = []): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'mpk');
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withUserAgent('Mozilla/5.0 (compatible; ScoutEdge/1.0)')
                ->sink($tmp)
                ->get(self::BASE.'/'.$path);

            if (! $response->successful()) {
                Log::info('MoneyPuckService: download non-2xx', ['path' => $path, 'status' => $response->status()]);
                return [];
            }

            $stream = fopen($tmp, 'r');
            $header = fgetcsv($stream);
            if (! is_array($header)) {
                fclose($stream);
                return [];
            }

            // teams.csv repeats the "team" column; the first occurrence wins.
            $wanted = $columns === [] ? null : array_flip($columns);
            $rows = [];
            while (($line = fgetcsv($stream)) !== false) {
                if (count($line) < count($header)) {
                    continue;
                }
                $row = [];
                foreach ($header as $i => $col) {
                    if ($wanted !== null && ! isset($wanted[$col])) {
                        continue;
                    }
                    if (! array_key_exists($col, $row)) {
                        $row[$col] = $line[$i];
                    }
                }
                $rows[] = $row;
            }
            fclose($stream);

            return $rows;
        } finally {
            @unlink($tmp);
        }
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, float|int>>
     */
    private function reduceSkaters(array $rows): array
    {
        $bySituation = [];
        foreach ($rows as $r) {
            $id = (int) ($r['playerId'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $bySituation[$id][(string) ($r['situation'] ?? '')] = $r;
        }

        $out = [];
        foreach ($bySituation as $id => $sits) {
            $all = $sits['all'] ?? null;
            if ($all === null) {
                continue;
            }
            $gp = (int) $all['games_played'];
            if ($gp <= 0) {
                continue;
            }
            $pp = $sits['5on4'] ?? null;
            $oz = (float) $all['I_F_oZoneShiftStarts'];
            $dz = (float) $all['I_F_dZoneShiftStarts'];
            $goals = (float) $all['I_F_goals'];
            $ixg   = (float) $all['I_F_xGoals'];

            $out[$id] = [
                'gp'             => $gp,
                'hd_per_game'    => round((float) $all['I_F_highDangerShots'] / $gp, 3),
                'ixg_per_game'   => round($ixg / $gp, 3),
                'goals'          => (int) $goals,
                'ixg'            => round($ixg, 2),
                'goals_above_x'  => round($goals - $ixg, 2),
                'pp_goal_share'  => $goals > 0 && $pp !== null ? round((float) $pp['I_F_goals'] / $goals, 3) : null,
                'toi_per_game'   => round((float) $all['icetime'] / $gp, 1),
                'pp_toi_per_game'=> $pp !== null ? round((float) $pp['icetime'] / $gp, 1) : null,
                'ozs_pct'        => ($oz + $dz) > 0 ? round($oz / ($oz + $dz), 3) : null,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<int, array<string, float|int>>
     */
    private function reduceGoalies(array $rows): array
    {
        $out = [];
        foreach ($rows as $r) {
            if (($r['situation'] ?? '') !== 'all') {
                continue;
            }
            $id = (int) ($r['playerId'] ?? 0);
            $gp = (int) ($r['games_played'] ?? 0);
            if ($id <= 0 || $gp <= 0) {
                continue;
            }
            $hdShots = (float) $r['highDangerShots'];
            $lmShots = (float) $r['lowDangerShots'] + (float) $r['mediumDangerShots'];
            $lmGoals = (float) $r['lowDangerGoals'] + (float) $r['mediumDangerGoals'];

            $out[$id] = [
                'gp'            => $gp,
                'team'          => (string) $r['team'],
                'gsax_per_game' => round(((float) $r['xGoals'] - (float) $r['goals']) / $gp, 3),
                'hd_sv'         => $hdShots > 0 ? round(1 - (float) $r['highDangerGoals'] / $hdShots, 3) : null,
                'ldmd_sv'       => $lmShots > 0 ? round(1 - $lmGoals / $lmShots, 4) : null,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, string>>  $rows
     * @return array<string, array<string, float|int>>
     */
    private function reduceTeams(array $rows): array
    {
        $bySituation = [];
        foreach ($rows as $r) {
            $code = strtoupper((string) ($r['team'] ?? ''));
            if ($code === '') {
                continue;
            }
            $bySituation[$code][(string) ($r['situation'] ?? '')] = $r;
        }

        $out = [];
        foreach ($bySituation as $code => $sits) {
            $all = $sits['all'] ?? null;
            if ($all === null) {
                continue;
            }
            $gp = (int) $all['games_played'];
            if ($gp <= 0) {
                continue;
            }
            $pk = $sits['4on5'] ?? null;
            $pkSeconds = $pk !== null ? (float) $pk['iceTime'] : 0.0;

            $out[$code] = [
                'gp'               => $gp,
                'xga_per_game'     => round((float) $all['xGoalsAgainst'] / $gp, 3),
                'pace'             => round(((float) $all['shotAttemptsFor'] + (float) $all['shotAttemptsAgainst']) / $gp, 2),
                'pk_min_per_game'  => round($pkSeconds / 60 / $gp, 2),
                'pk_xga_per_60'    => $pkSeconds > 0 ? round((float) $pk['xGoalsAgainst'] / $pkSeconds * 3600, 2) : null,
            ];
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, float|int|string|null>>  $goalies
     * @param  array<string, array<string, float|int|null>>  $teams
     * @return array<string, float>
     */
    private function leagueAverages(array $goalies, array $teams): array
    {
        $avg = static function (array $vals): ?float {
            $vals = array_values(array_filter($vals, static fn ($v) => is_numeric($v)));
            return $vals === [] ? null : array_sum($vals) / count($vals);
        };

        $regulars = array_filter($goalies, static fn ($g) => (int) $g['gp'] >= 5);

        return array_filter([
            'xga_per_game'    => $avg(array_column($teams, 'xga_per_game')),
            'pace'            => $avg(array_column($teams, 'pace')),
            'pk_min_per_game' => $avg(array_column($teams, 'pk_min_per_game')),
            'pk_xga_per_60'   => $avg(array_column($teams, 'pk_xga_per_60')),
            'hd_sv'           => $avg(array_column($regulars, 'hd_sv')),
            'ldmd_sv'         => $avg(array_column($regulars, 'ldmd_sv')),
        ], static fn ($v) => $v !== null);
    }
}
