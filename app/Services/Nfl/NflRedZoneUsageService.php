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
 * Real red-zone roles from nflverse's free play-by-play release: every
 * target and carry inside the opponent's 20, 10 and 5, per player, with
 * the team's own red-zone volume in the same games for a share.
 *
 * Each red-zone look is weighted by how often a look from that spot ends
 * in a touchdown league-wide (a carry at the 2 scores about half the
 * time, a target at the 18 about one in seven), so a player's total is
 * his red-zone expected touchdowns per game: role and offense in one
 * number.
 *
 * One ~16 MB gzip download (updated daily during the season), streamed
 * and reduced to a compact per-player map keyed by ESPN id, cached 12h.
 * Fail-soft to an empty map; NflRedZoneService then falls back to its
 * box-score proxy.
 */
final class NflRedZoneUsageService
{
    private const PBP_URL = 'https://github.com/nflverse/nflverse-data/releases/download/pbp/play_by_play_%d.csv.gz';

    private const TIMEOUT = 90;
    private const TTL     = 43200;

    /** Recent window, in the player's own games. */
    private const RECENT_GAMES = 4;

    public function __construct(private readonly NflverseStatsService $stats) {}

    /** @var array<string, array<int, array<string, float|int>>> */
    private array $memo = [];

    /**
     * Red-zone usage for one player, or null without a sample.
     *
     * @return array<string, float|int>|null
     */
    public function player(int $espnId): ?array
    {
        return $this->dataset()[$espnId] ?? null;
    }

    /**
     * League-wide TD rate of a red-zone look by distance and kind.
     */
    public static function lookValue(int $yardline, bool $isCarry): float
    {
        if ($isCarry) {
            return match (true) {
                $yardline <= 2  => 0.50,
                $yardline <= 5  => 0.33,
                $yardline <= 10 => 0.17,
                default         => 0.07,
            };
        }

        return match (true) {
            $yardline <= 5  => 0.38,
            $yardline <= 10 => 0.27,
            default         => 0.14,
        };
    }

    /**
     * @return array<int, array<string, float|int>>
     */
    public function dataset(): array
    {
        $season = NflverseStatsService::seasonFor(CarbonImmutable::now(config('app.timezone')));
        $key = CacheSchema::key('nflverse.redzone', $season);

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $cached = Cache::get($key);
        if (is_array($cached) && $cached !== []) {
            return $this->memo[$key] = $cached;
        }

        try {
            $built = $this->build($season);
        } catch (Throwable $e) {
            Log::warning('NflRedZoneUsageService: build failed', ['season' => $season, 'error' => $e->getMessage()]);
            $built = [];
        }

        if ($built !== []) {
            Cache::put($key, $built, self::TTL);
        }

        return $this->memo[$key] = $built;
    }

    /**
     * @return array<int, array<string, float|int>>
     */
    private function build(int $season): array
    {
        $idMap = $this->stats->gsisToEspn();
        if ($idMap === []) {
            return [];
        }

        // game => team => [rz looks, rz xTD, inside-10 looks]
        $teamGame = [];
        // gsis => game => [team, rz, xtd, gl, g5c, rz_tgt, rz_car, week]
        $playerGame = [];

        $this->eachPlay(sprintf(self::PBP_URL, $season), function (array $c) use (&$teamGame, &$playerGame): void {
            [$game, $week, $team, $yard, $type, $rusher, $receiver] = $c;
            $isCarry = $type === 'run';
            $pid = $isCarry ? $rusher : $receiver;
            if ($pid === '') {
                return;
            }
            $playerGame[$pid][$game] ??= ['team' => $team, 'week' => $week, 'rz' => 0, 'xtd' => 0.0, 'gl' => 0, 'g5c' => 0, 'rz_tgt' => 0, 'rz_car' => 0];
            if ($yard > 20) {
                return;
            }
            $value = self::lookValue($yard, $isCarry);
            $teamGame[$game][$team] ??= ['rz' => 0, 'xtd' => 0.0, 'gl' => 0];
            $teamGame[$game][$team]['rz']++;
            $teamGame[$game][$team]['xtd'] += $value;

            $pg = &$playerGame[$pid][$game];
            $pg['rz']++;
            $pg['xtd'] += $value;
            $pg[$isCarry ? 'rz_car' : 'rz_tgt']++;
            if ($yard <= 10) {
                $teamGame[$game][$team]['gl']++;
                $pg['gl']++;
            }
            if ($isCarry && $yard <= 5) {
                $pg['g5c']++;
            }
            unset($pg);
        });

        $out = [];
        foreach ($playerGame as $gsis => $games) {
            $espn = $idMap[$gsis] ?? null;
            if ($espn === null) {
                continue;
            }
            uasort($games, static fn ($a, $b) => $b['week'] <=> $a['week']);
            $sum = static function (array $set) use ($teamGame): array {
                $t = ['rz' => 0, 'xtd' => 0.0, 'gl' => 0, 'g5c' => 0, 'rz_tgt' => 0, 'rz_car' => 0, 'team_xtd' => 0.0, 'team_gl' => 0];
                foreach ($set as $game => $g) {
                    foreach (['rz', 'xtd', 'gl', 'g5c', 'rz_tgt', 'rz_car'] as $k) {
                        $t[$k] += $g[$k];
                    }
                    $t['team_xtd'] += $teamGame[$game][$g['team']]['xtd'] ?? 0.0;
                    $t['team_gl']  += $teamGame[$game][$g['team']]['gl'] ?? 0;
                }
                return $t;
            };
            $all = $sum($games);
            $recent = $sum(array_slice($games, 0, self::RECENT_GAMES, true));
            $gp = count($games);
            $rgp = min($gp, self::RECENT_GAMES);
            if ($all['rz'] === 0 && $gp < 3) {
                continue;
            }
            $out[(int) $espn] = [
                'gp'            => $gp,
                'rz_per_game'   => round($all['rz'] / $gp, 2),
                'rz_tgt_pg'     => round($all['rz_tgt'] / $gp, 2),
                'rz_car_pg'     => round($all['rz_car'] / $gp, 2),
                'gl_per_game'   => round($all['gl'] / $gp, 2),
                'g5_carries'    => $all['g5c'],
                'xtd_per_game'  => round($all['xtd'] / $gp, 3),
                'xtd_share'     => $all['team_xtd'] > 0 ? round($all['xtd'] / $all['team_xtd'], 3) : 0.0,
                'gl_share'      => $all['team_gl'] > 0 ? round($all['gl'] / $all['team_gl'], 3) : 0.0,
                'recent_games'  => $rgp,
                'xtd_pg_recent' => round($recent['xtd'] / max(1, $rgp), 3),
                'xtd_share_recent' => $recent['team_xtd'] > 0 ? round($recent['xtd'] / $recent['team_xtd'], 3) : 0.0,
            ];
        }

        return $out;
    }

    /**
     * Stream the gzip play-by-play and hand each counted play to $fn as
     * [game_id, week, posteam, yardline_100, play_type, rusher, receiver].
     * Kneels, spikes, two-point tries and penalty no-plays are skipped.
     */
    private function eachPlay(string $url, callable $fn): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'nflpbp');
        try {
            $response = Http::timeout(self::TIMEOUT)
                ->withUserAgent('Mozilla/5.0 (compatible; ScoutEdge/1.0)')
                ->sink($tmp)
                ->get($url);
            if (! $response->successful()) {
                Log::info('NflRedZoneUsageService: download non-2xx', ['url' => $url, 'status' => $response->status()]);
                return;
            }

            $stream = fopen('compress.zlib://'.$tmp, 'r');
            if ($stream === false) {
                return;
            }
            $header = fgetcsv($stream);
            if (! is_array($header)) {
                fclose($stream);
                return;
            }
            $col = array_flip($header);
            foreach (['game_id', 'season_type', 'week', 'posteam', 'yardline_100', 'play_type', 'rusher_player_id', 'receiver_player_id', 'two_point_attempt', 'qb_kneel', 'qb_spike'] as $need) {
                if (! isset($col[$need])) {
                    fclose($stream);
                    Log::warning('NflRedZoneUsageService: missing column', ['column' => $need]);
                    return;
                }
            }

            $teamMap = ['LA' => 'LAR', 'WAS' => 'WSH'];
            while (($r = fgetcsv($stream)) !== false) {
                $type = $r[$col['play_type']] ?? '';
                if ($type !== 'run' && $type !== 'pass') {
                    continue;
                }
                $st = $r[$col['season_type']] ?? '';
                if (($st !== 'REG' && $st !== 'POST')
                    || ($r[$col['two_point_attempt']] ?? '') === '1'
                    || ($r[$col['qb_kneel']] ?? '') === '1'
                    || ($r[$col['qb_spike']] ?? '') === '1') {
                    continue;
                }
                $yard = $r[$col['yardline_100']] ?? '';
                if (! is_numeric($yard)) {
                    continue;
                }
                $team = strtoupper((string) ($r[$col['posteam']] ?? ''));
                $fn([
                    (string) $r[$col['game_id']],
                    (int) $r[$col['week']],
                    $teamMap[$team] ?? $team,
                    (int) $yard,
                    $type,
                    $type === 'run' ? (string) ($r[$col['rusher_player_id']] ?? '') : '',
                    $type === 'pass' ? (string) ($r[$col['receiver_player_id']] ?? '') : '',
                ]);
            }
            fclose($stream);
        } finally {
            @unlink($tmp);
        }
    }
}
