<?php

declare(strict_types=1);

namespace App\Services\Nfl;

use App\Support\CacheSchema;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Season-to-date usage and efficiency from nflverse's free weekly player
 * stats release (GitHub). Gives us what ESPN's box scores don't:
 * WOPR (weighted target + air-yard share), carry share of team rushes,
 * aDOT, team pace, and rushing EPA for and against.
 *
 * nflverse keys players by GSIS id; the players release maps those to
 * ESPN ids so rows join to the slate. Team codes are translated to the
 * ESPN set (LA → LAR, WAS → WSH).
 *
 * Two downloads (~15 MB total) reduced to a compact map and cached 12h;
 * the id map is cached for a week. Fail-soft to empty maps.
 */
final class NflverseStatsService
{
    private const STATS_URL   = 'https://github.com/nflverse/nflverse-data/releases/download/stats_player/stats_player_week_%d.csv';
    private const PLAYERS_URL = 'https://github.com/nflverse/nflverse-data/releases/download/players/players.csv';

    private const TIMEOUT = 30;
    private const TTL     = 43200;
    private const ID_TTL  = 604800;

    private const TEAM_MAP = ['LA' => 'LAR', 'WAS' => 'WSH'];

    private const DB_POSITIONS = ['CB', 'S', 'SAF', 'FS', 'SS', 'DB'];

    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    /**
     * @return array<string, float|int|string|null>|null
     */
    public function player(int $espnId): ?array
    {
        return $this->dataset()['players'][$espnId] ?? null;
    }

    /**
     * @return array<string, float|int|null>|null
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
     * ESPN ids of a team's regular defensive backs (cornerbacks and
     * safeties with a real weekly workload).
     *
     * @return array<int, int>
     */
    public function keyDefensiveBacks(string $code): array
    {
        return $this->dataset()['key_dbs'][strtoupper($code)] ?? [];
    }

    public static function seasonFor(CarbonImmutable $now): int
    {
        return $now->month >= 3 ? $now->year : $now->year - 1;
    }

    /**
     * @return array{players: array<int, array<string, mixed>>, teams: array<string, array<string, mixed>>, league: array<string, float>, key_dbs: array<string, array<int, int>>}
     */
    public function dataset(): array
    {
        $season = self::seasonFor(CarbonImmutable::now(config('app.timezone')));
        $key = CacheSchema::key('nflverse.season', $season);

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $cached = Cache::get($key);
        if (is_array($cached) && ($cached['players'] ?? []) !== []) {
            return $this->memo[$key] = $cached;
        }

        $empty = ['players' => [], 'teams' => [], 'league' => [], 'key_dbs' => []];
        try {
            $built = $this->build($season);
        } catch (Throwable $e) {
            Log::warning('NflverseStatsService: build failed', ['season' => $season, 'error' => $e->getMessage()]);
            $built = $empty;
        }

        if ($built['players'] !== []) {
            Cache::put($key, $built, self::TTL);
        }

        return $this->memo[$key] = $built;
    }

    /**
     * @return array{players: array<int, array<string, mixed>>, teams: array<string, array<string, mixed>>, league: array<string, float>, key_dbs: array<string, array<int, int>>}
     */
    private function build(int $season): array
    {
        $idMap = $this->idMap();
        // Single streaming pass: team-week totals are accumulated in place
        // and only mapped skill players / DBs are kept, as numbers. Holding
        // every raw row (150 string columns x 15k) costs well over 100 MB.
        $teamWeek = [];
        $teamRushEpa = [];
        $defRushEpa = [];
        $rows = [];
        $num = static fn (array $r, string $k): float => is_numeric($r[$k] ?? null) ? (float) $r[$k] : 0.0;
        $skill = ['QB', 'RB', 'WR', 'TE', 'FB'];

        $this->eachCsvRow(sprintf(self::STATS_URL, $season), function (array $r) use (&$teamWeek, &$teamRushEpa, &$defRushEpa, &$rows, $num, $idMap, $skill): void {
            if (($r['season_type'] ?? '') !== 'REG') {
                return;
            }
            $team = $this->teamCode((string) $r['team']);
            $opp  = $this->teamCode((string) $r['opponent_team']);
            $wk   = (int) $r['week'];
            $pos  = (string) ($r['position'] ?? '');
            $carries = $num($r, 'carries');
            $targets = $num($r, 'targets');

            $teamWeek[$team][$wk] ??= ['carries' => 0.0, 'targets' => 0.0, 'plays' => 0.0];
            $teamWeek[$team][$wk]['carries'] += $carries;
            $teamWeek[$team][$wk]['targets'] += $targets;
            $teamWeek[$team][$wk]['plays']   += $num($r, 'attempts') + $num($r, 'sacks_suffered') + $carries;

            if ($carries > 0 && $pos !== 'QB') {
                $epa = $num($r, 'rushing_epa');
                $teamRushEpa[$team][0] = ($teamRushEpa[$team][0] ?? 0) + $epa;
                $teamRushEpa[$team][1] = ($teamRushEpa[$team][1] ?? 0) + $carries;
                $defRushEpa[$opp][0] = ($defRushEpa[$opp][0] ?? 0) + $epa;
                $defRushEpa[$opp][1] = ($defRushEpa[$opp][1] ?? 0) + $carries;
            }

            $espn = $idMap[(string) ($r['player_id'] ?? '')] ?? null;
            $isDb = in_array($pos, self::DB_POSITIONS, true);
            if ($espn === null || (! $isDb && ! in_array($pos, $skill, true))) {
                return;
            }
            $rows[] = [
                'espn' => $espn, 'team' => $team, 'week' => $wk, 'pos' => $pos, 'db' => $isDb,
                'name' => (string) ($r['player_display_name'] ?? $r['player_name'] ?? ''),
                'targets' => $targets, 'carries' => $carries,
                'air_yards' => $num($r, 'receiving_air_yards'),
                'tds' => $num($r, 'receiving_tds') + $num($r, 'rushing_tds'),
                'wopr' => $num($r, 'wopr'), 'tgt_share' => $num($r, 'target_share'),
                'db_load' => $num($r, 'def_tackles_solo') + $num($r, 'def_tackle_assists') + 2 * $num($r, 'def_pass_defended'),
            ];
        });

        $empty = ['players' => [], 'teams' => [], 'league' => [], 'key_dbs' => []];
        if ($rows === [] || $idMap === []) {
            return $empty;
        }

        $teams = [];
        foreach ($teamWeek as $team => $weeks) {
            $gp = count($weeks);
            $teams[$team] = [
                'gp'                => $gp,
                'plays_per_game'    => round(array_sum(array_column($weeks, 'plays')) / $gp, 1),
                'rush_epa'          => isset($teamRushEpa[$team]) && $teamRushEpa[$team][1] > 0 ? round($teamRushEpa[$team][0] / $teamRushEpa[$team][1], 3) : null,
                'rush_epa_allowed'  => isset($defRushEpa[$team]) && $defRushEpa[$team][1] > 0 ? round($defRushEpa[$team][0] / $defRushEpa[$team][1], 3) : null,
            ];
        }

        // Per-player weekly lines, newest first.
        $byPlayer = [];
        $dbLoad = [];
        foreach ($rows as $r) {
            $espn = $r['espn'];
            $team = $r['team'];
            $wk   = $r['week'];

            if ($r['db']) {
                $dbLoad[$espn]['team'] = $team;
                $dbLoad[$espn]['last_week'] = max($dbLoad[$espn]['last_week'] ?? 0, $wk);
                $dbLoad[$espn]['games'] = ($dbLoad[$espn]['games'] ?? 0) + 1;
                $dbLoad[$espn]['load'] = ($dbLoad[$espn]['load'] ?? 0) + $r['db_load'];
                continue;
            }

            $tw = $teamWeek[$team][$wk] ?? ['carries' => 0, 'targets' => 0];
            $byPlayer[$espn][] = [
                'week'        => $wk,
                'team'        => $team,
                'pos'         => $r['pos'],
                'name'        => $r['name'],
                'targets'     => $r['targets'],
                'carries'     => $r['carries'],
                'air_yards'   => $r['air_yards'],
                'tds'         => $r['tds'],
                'wopr'        => $r['wopr'],
                'tgt_share'   => $r['tgt_share'],
                'carry_share' => $tw['carries'] > 0 ? $r['carries'] / $tw['carries'] : 0.0,
                'opp_share'   => ($tw['carries'] + $tw['targets']) > 0
                    ? ($r['carries'] + $r['targets']) / ($tw['carries'] + $tw['targets'])
                    : 0.0,
            ];
        }

        $players = [];
        foreach ($byPlayer as $espn => $weeks) {
            usort($weeks, static fn ($a, $b) => $b['week'] <=> $a['week']);
            $gp = count($weeks);
            $l3 = array_slice($weeks, 0, 3);
            $avg = static fn (array $set, string $k): float => $set === [] ? 0.0 : array_sum(array_column($set, $k)) / count($set);
            $targets = array_sum(array_column($weeks, 'targets'));

            $players[$espn] = [
                'gp'                => $gp,
                'team'              => $weeks[0]['team'],
                'pos'               => $weeks[0]['pos'],
                'name'              => $weeks[0]['name'] ?? '',
                'last_week'         => $weeks[0]['week'],
                'targets_per_game'  => round($targets / $gp, 2),
                'carries_per_game'  => round(array_sum(array_column($weeks, 'carries')) / $gp, 2),
                'tds_per_game'      => round(array_sum(array_column($weeks, 'tds')) / $gp, 3),
                'adot'              => $targets >= 10 ? round(array_sum(array_column($weeks, 'air_yards')) / $targets, 1) : null,
                'wopr'              => round($avg($weeks, 'wopr'), 3),
                'tgt_share'         => round($avg($weeks, 'tgt_share'), 3),
                'carry_share'       => round($avg($weeks, 'carry_share'), 3),
                'opp_share'         => round($avg($weeks, 'opp_share'), 3),
                'tgt_share_l3'      => round($avg($l3, 'tgt_share'), 3),
                'carry_share_l3'    => round($avg($l3, 'carry_share'), 3),
                'opp_share_l3'      => round($avg($l3, 'opp_share'), 3),
            ];
        }

        // Regular DBs: 4+ games, recent, and a real per-game workload.
        $latestWeek = max(array_map(static fn ($r) => $r['week'], $rows));
        $keyDbs = [];
        foreach ($dbLoad as $espn => $d) {
            if ($d['games'] < 4 || $d['last_week'] < $latestWeek - 3) {
                continue;
            }
            $perGame = $d['load'] / $d['games'];
            if ($perGame >= 3.5) {
                $keyDbs[$d['team']][] = ['id' => (int) $espn, 'load' => $perGame];
            }
        }
        foreach ($keyDbs as $team => $list) {
            usort($list, static fn ($a, $b) => $b['load'] <=> $a['load']);
            $keyDbs[$team] = array_map(static fn ($x) => $x['id'], array_slice($list, 0, 5));
        }

        $mean = static function (array $vals): ?float {
            $vals = array_values(array_filter($vals, static fn ($v) => is_numeric($v)));
            return $vals === [] ? null : array_sum($vals) / count($vals);
        };

        return [
            'players' => $players,
            'teams'   => $teams,
            'league'  => array_filter([
                'plays_per_game'   => $mean(array_column($teams, 'plays_per_game')),
                'rush_epa'         => $mean(array_column($teams, 'rush_epa')),
                'rush_epa_allowed' => $mean(array_column($teams, 'rush_epa_allowed')),
            ], static fn ($v) => $v !== null),
            'key_dbs' => $keyDbs,
            'latest_week' => $latestWeek,
        ];
    }

    /**
     * Opportunity a team's absent players leave behind, and who inherits it.
     *
     * A skill player counts as vacating work when he was part of the team's
     * recent usage (played in one of the last two weeks, with a real L3
     * target or carry share) and is out for this game. His L3 target share
     * is split among the remaining recent pass catchers and his L3 carry
     * share among the remaining backs, each in proportion to their own L3
     * share. Earlier absences are already baked into everyone's L3 numbers.
     *
     * @param  callable(int): bool  $isOut  espn id → out for this game
     * @return array{gains: array<int, array{targets: float, carries: float}>, out: array<int, string>}
     */
    public function vacatedOpportunity(string $team, callable $isOut): array
    {
        $data = $this->dataset();
        $latest = (int) ($data['latest_week'] ?? 0);
        $team = strtoupper($team);
        $recent = [];
        foreach ($data['players'] as $espn => $p) {
            if (($p['team'] ?? '') === $team && isset($p['last_week']) && (int) $p['last_week'] >= $latest - 1) {
                $recent[(int) $espn] = $p;
            }
        }

        $vacT = $vacC = 0.0;
        $out = [];
        $stay = [];
        foreach ($recent as $espn => $p) {
            $t = (float) ($p['tgt_share_l3'] ?? 0);
            $c = (float) ($p['carry_share_l3'] ?? 0);
            if ($isOut($espn)) {
                if ($t >= 0.10 || ($c >= 0.15 && ($p['pos'] ?? '') !== 'QB')) {
                    $vacT += $t;
                    $vacC += ($p['pos'] ?? '') === 'QB' ? 0.0 : $c;
                    $out[$espn] = (string) ($p['name'] ?? '');
                }
                continue;
            }
            $stay[$espn] = $p;
        }

        $gains = [];
        if ($out !== []) {
            $tw = $cw = [];
            foreach ($stay as $espn => $p) {
                $pos = (string) ($p['pos'] ?? '');
                if (in_array($pos, ['WR', 'TE', 'RB', 'FB'], true)) {
                    $tw[$espn] = max(0.01, (float) ($p['tgt_share_l3'] ?? 0));
                }
                if (in_array($pos, ['RB', 'FB'], true)) {
                    $cw[$espn] = max(0.01, (float) ($p['carry_share_l3'] ?? 0));
                }
            }
            $sumT = array_sum($tw);
            $sumC = array_sum($cw);
            foreach ($stay as $espn => $p) {
                $g = [
                    'targets' => $sumT > 0 && isset($tw[$espn]) ? round($vacT * $tw[$espn] / $sumT, 3) : 0.0,
                    'carries' => $sumC > 0 && isset($cw[$espn]) ? round($vacC * $cw[$espn] / $sumC, 3) : 0.0,
                ];
                if ($g['targets'] > 0 || $g['carries'] > 0) {
                    $gains[$espn] = $g;
                }
            }
        }

        return ['gains' => $gains, 'out' => $out];
    }

    /**
     * GSIS id → ESPN id map, shared with the play-by-play services.
     *
     * @return array<string, int>
     */
    public function gsisToEspn(): array
    {
        return $this->idMap();
    }

    /**
     * GSIS id → ESPN id for every player active in the last two seasons.
     *
     * @return array<string, int>
     */
    private function idMap(): array
    {
        $key = CacheSchema::key('nflverse.idmap');
        $cached = Cache::get($key);
        if (is_array($cached) && $cached !== []) {
            return $cached;
        }

        $minSeason = self::seasonFor(CarbonImmutable::now(config('app.timezone'))) - 1;
        $map = [];
        $this->eachCsvRow(self::PLAYERS_URL, function (array $r) use (&$map, $minSeason): void {
            $gsis = (string) ($r['gsis_id'] ?? '');
            $espn = $r['espn_id'] ?? '';
            if ($gsis === '' || ! is_numeric($espn) || (int) ($r['last_season'] ?? 0) < $minSeason) {
                return;
            }
            $map[$gsis] = (int) $espn;
        });

        if ($map !== []) {
            Cache::put($key, $map, self::ID_TTL);
        }

        return $map;
    }

    /**
     * Stream a CSV download row by row as associative arrays.
     */
    private function eachCsvRow(string $url, callable $fn): void
    {
        // Streamed to disk so a 7 MB CSV never sits in memory as one string.
        $tmp = tempnam(sys_get_temp_dir(), 'nflv');
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withUserAgent('Mozilla/5.0 (compatible; ScoutEdge/1.0)')
                ->sink($tmp)
                ->get($url);

            if (! $response->successful()) {
                Log::info('NflverseStatsService: download non-2xx', ['url' => $url, 'status' => $response->status()]);
                return;
            }

            $stream = fopen($tmp, 'r');
            $header = fgetcsv($stream);
            if (is_array($header)) {
                $n = count($header);
                while (($line = fgetcsv($stream)) !== false) {
                    if (count($line) === $n) {
                        $fn(array_combine($header, $line));
                    }
                }
            }
            fclose($stream);
        } finally {
            @unlink($tmp);
        }
    }

    private function teamCode(string $code): string
    {
        $code = strtoupper($code);
        return self::TEAM_MAP[$code] ?? $code;
    }
}
