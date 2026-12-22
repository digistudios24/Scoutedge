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
 * Recent chance quality from the NHL play-by-play feed.
 *
 * Every unblocked shot in the last four weeks gets an expected-goals
 * value from a logistic model fitted on 2026-27 play-by-play (distance,
 * angle, shot type, rebound, rush, manpower). From that:
 *
 *  - skater(): individual xG per game over his last 10 games
 *  - goalie(): goals saved above expected per start over his last 8
 *
 * Season numbers (MoneyPuck) are stable but slow; these catch role
 * changes, empty hot streaks and goalie slumps weeks earlier.
 *
 * Window xG is rescaled so it sums to the goals actually scored in the
 * window, which keeps it on the same footing as MoneyPuck's season xG.
 *
 * Each finished game is fetched once and cached as a compact per-player
 * summary. Fail-soft: missing games shrink the sample.
 */
final class NhlRecentChancesService
{
    private const WINDOW_DAYS = 28;

    private const SKATER_GAMES = 10;

    private const GOALIE_STARTS = 8;

    /** Unblocked shots faced for an appearance to count as a start. */
    private const START_MIN_SHOTS = 20;

    private const GAME_TTL = 3024000; // 35 days

    /**
     * Logistic coefficients fitted on 26,869 unblocked, non-empty-net shots
     * from 325 regular-season games (Nov 7 - Dec 21, 2026). Holdout log
     * loss 0.2106 vs 0.2555 for a constant rate; decile calibration within
     * about one point. Rebound and rush come out slightly negative once
     * distance and angle are in: those chances matter because they're
     * close and straight on, which the geometry terms already price.
     */
    private const COEF = [
        'intercept' => -1.02952,
        'dist'      => -0.03083,
        'angle'     => 0.01443,
        'snap'      => 0.26088,
        'slap'      => 0.41777,
        'backhand'  => -0.55101,
        'tip'       => -1.06105,
        'deflected' => -0.66894,
        'wrap'      => -0.95247,
        'other'     => -0.08942,
        'rebound'   => -0.31575,
        'rush'      => -0.28482,
        'pp'        => 0.21900,
        'sh'        => 0.15880,
        'dist2'     => -0.02269, // dist^2 / 100
        'angle2'    => -0.02764, // angle^2 / 100
        'distangle' => -0.06459, // dist * angle / 100
    ];

    /** @var array<string, array<string, mixed>> */
    private array $memo = [];

    /**
     * @return array{games:int, ixg_per_game:float, goals:int}|null
     */
    public function skater(int $nhlId, CarbonImmutable $asOf): ?array
    {
        return $this->window($asOf)['skaters'][$nhlId] ?? null;
    }

    /**
     * @return array{starts:int, gsax_per_game:float, ga:int, xga:float}|null
     */
    public function goalie(int $nhlId, CarbonImmutable $asOf): ?array
    {
        return $this->window($asOf)['goalies'][$nhlId] ?? null;
    }

    /**
     * @return array{skaters: array<int, array<string, mixed>>, goalies: array<int, array<string, mixed>>, scale: float}
     */
    private function window(CarbonImmutable $asOf): array
    {
        $day = $asOf->toDateString();
        if (isset($this->memo[$day])) {
            return $this->memo[$day];
        }

        return $this->memo[$day] = Cache::remember(CacheSchema::key('nhl.recent_form', $day), 3600, function () use ($asOf) {
            $ids = [];
            for ($i = 1; $i <= self::WINDOW_DAYS; $i++) {
                $date = $asOf->subDays($i)->toDateString();
                foreach ($this->finishedGameIds($date) as $gid) {
                    $ids[$gid] = $date;
                }
            }
            $summaries = $this->summaries(array_keys($ids));

            $skaterGames = [];
            $goalieGames = [];
            $xgTotal = 0.0;
            $goalTotal = 0;
            foreach ($summaries as $gid => $s) {
                $date = $ids[$gid];
                foreach ($s['k'] as $pid => [$xg, $g]) {
                    $skaterGames[$pid][] = [$date, $xg, $g];
                    $xgTotal += $xg;
                    $goalTotal += $g;
                }
                foreach ($s['g'] as $pid => [$xga, $ga, $n]) {
                    if ($n >= self::START_MIN_SHOTS) {
                        $goalieGames[$pid][] = [$date, $xga, $ga];
                    }
                }
            }
            $scale = $xgTotal > 0 ? $goalTotal / $xgTotal : 1.0;

            $skaters = [];
            foreach ($skaterGames as $pid => $games) {
                usort($games, static fn ($a, $b) => strcmp($b[0], $a[0]));
                $last = array_slice($games, 0, self::SKATER_GAMES);
                $n = count($last);
                $skaters[$pid] = [
                    'games'        => $n,
                    'ixg_per_game' => round(array_sum(array_column($last, 1)) * $scale / $n, 3),
                    'goals'        => (int) array_sum(array_column($last, 2)),
                ];
            }

            $goalies = [];
            foreach ($goalieGames as $pid => $games) {
                usort($games, static fn ($a, $b) => strcmp($b[0], $a[0]));
                $last = array_slice($games, 0, self::GOALIE_STARTS);
                $n = count($last);
                $xga = array_sum(array_column($last, 1)) * $scale;
                $ga = (int) array_sum(array_column($last, 2));
                $goalies[$pid] = [
                    'starts'        => $n,
                    'gsax_per_game' => round(($xga - $ga) / $n, 3),
                    'ga'            => $ga,
                    'xga'           => round($xga, 2),
                ];
            }

            return ['skaters' => $skaters, 'goalies' => $goalies, 'scale' => round($scale, 3)];
        });
    }

    /**
     * Regular-season games on a date that have finished.
     *
     * @return array<int, int>
     */
    private function finishedGameIds(string $date): array
    {
        $key = CacheSchema::key('nhl.finished_games', $date);
        $cached = Cache::get($key);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $response = Http::timeout(10)->acceptJson()->get('https://api-web.nhle.com/v1/score/'.$date);
            if (! $response->successful()) {
                return [];
            }
            $ids = [];
            $allFinal = true;
            foreach ($response->json('games') ?? [] as $g) {
                if ((int) ($g['gameType'] ?? 0) !== 2) {
                    continue;
                }
                if (in_array($g['gameState'] ?? '', ['OFF', 'FINAL'], true)) {
                    $ids[] = (int) $g['id'];
                } else {
                    $allFinal = false;
                }
            }
        } catch (Throwable $e) {
            Log::info('NhlRecentChancesService: score fetch failed', ['date' => $date, 'error' => $e->getMessage()]);
            return [];
        }

        Cache::put($key, $ids, $allFinal ? self::GAME_TTL : 1800);

        return $ids;
    }

    /**
     * Per-game summaries, pooled 8 at a time for the uncached ones.
     *
     * @param  array<int, int>  $gameIds
     * @return array<int, array{k: array<int, array{0: float, 1: int}>, g: array<int, array{0: float, 1: int, 2: int}>}>
     */
    private function summaries(array $gameIds): array
    {
        $out = [];
        $missing = [];
        foreach ($gameIds as $gid) {
            $cached = Cache::get(CacheSchema::key('nhl.pbp_xg', $gid));
            if (is_array($cached)) {
                $out[$gid] = $cached;
            } else {
                $missing[] = $gid;
            }
        }

        foreach (array_chunk($missing, 8) as $chunk) {
            try {
                $responses = Http::pool(fn (Pool $pool) => array_map(
                    fn ($gid) => $pool->as("g{$gid}")->timeout(15)->acceptJson()
                        ->get("https://api-web.nhle.com/v1/gamecenter/{$gid}/play-by-play"),
                    $chunk,
                ));
            } catch (Throwable $e) {
                Log::info('NhlRecentChancesService: pbp pool failed', ['error' => $e->getMessage()]);
                continue;
            }
            foreach ($chunk as $gid) {
                $resp = $responses["g{$gid}"] ?? null;
                if (! $resp instanceof Response || ! $resp->successful()) {
                    continue;
                }
                $body = $resp->json();
                unset($resp);
                if (! is_array($body) || ! in_array($body['gameState'] ?? '', ['OFF', 'FINAL'], true)) {
                    continue;
                }
                $summary = self::summarize(self::shots($body));
                Cache::put(CacheSchema::key('nhl.pbp_xg', $gid), $summary, self::GAME_TTL);
                $out[$gid] = $summary;
            }
            unset($responses);
        }

        return $out;
    }

    /**
     * @param  array<int, array<string, mixed>>  $shots
     * @return array{k: array<int, array{0: float, 1: int}>, g: array<int, array{0: float, 1: int, 2: int}>}
     */
    private static function summarize(array $shots): array
    {
        $k = [];
        $g = [];
        foreach ($shots as $s) {
            if ($s['empty_net']) {
                continue;
            }
            $xg = self::xg($s['features']);
            $k[$s['shooter']][0] = round(($k[$s['shooter']][0] ?? 0) + $xg, 4);
            $k[$s['shooter']][1] = ($k[$s['shooter']][1] ?? 0) + $s['goal'];
            if ($s['goalie'] > 0) {
                $g[$s['goalie']][0] = round(($g[$s['goalie']][0] ?? 0) + $xg, 4);
                $g[$s['goalie']][1] = ($g[$s['goalie']][1] ?? 0) + $s['goal'];
                $g[$s['goalie']][2] = ($g[$s['goalie']][2] ?? 0) + 1;
            }
        }
        return ['k' => $k, 'g' => $g];
    }

    /**
     * @param  array<string, float>  $f
     */
    public static function xg(array $f): float
    {
        $z = self::COEF['intercept'];
        foreach ($f as $name => $value) {
            $z += (self::COEF[$name] ?? 0.0) * $value;
        }
        $d = $f['dist'] ?? 0.0;
        $a = $f['angle'] ?? 0.0;
        $z += self::COEF['dist2'] * $d * $d / 100.0
            + self::COEF['angle2'] * $a * $a / 100.0
            + self::COEF['distangle'] * $d * $a / 100.0;
        return 1.0 / (1.0 + exp(-$z));
    }

    /**
     * Unblocked regular-time shots from a play-by-play body, with model
     * features. Public so the coefficient fit uses the exact same features.
     *
     * @param  array<string, mixed>  $pbp
     * @return array<int, array{shooter:int, goalie:int, goal:int, empty_net:bool, features: array<string, float>}>
     */
    public static function shots(array $pbp): array
    {
        $homeId = (int) ($pbp['homeTeam']['id'] ?? 0);
        $out = [];
        $prev = null;

        foreach ($pbp['plays'] ?? [] as $play) {
            $type = (string) ($play['typeDescKey'] ?? '');
            $d = $play['details'] ?? [];
            $period = (int) ($play['periodDescriptor']['number'] ?? 0);
            $periodType = (string) ($play['periodDescriptor']['periodType'] ?? '');
            $t = self::seconds((string) ($play['timeInPeriod'] ?? '0:00'));
            $x = isset($d['xCoord']) ? (float) $d['xCoord'] : null;
            $y = isset($d['yCoord']) ? (float) $d['yCoord'] : null;

            if (in_array($type, ['goal', 'shot-on-goal', 'missed-shot'], true)
                && $periodType !== 'SO' && $x !== null && $y !== null) {
                $team = (int) ($d['eventOwnerTeamId'] ?? 0);
                $isHome = $team === $homeId;
                $homeDefends = (string) ($play['homeTeamDefendingSide'] ?? '');
                // Home attacks the end it doesn't defend; away attacks the
                // end home defends. Fall back to the shot's own half.
                $netX = match (true) {
                    $homeDefends === 'left'  => $isHome ? 89.0 : -89.0,
                    $homeDefends === 'right' => $isHome ? -89.0 : 89.0,
                    default                  => $x >= 0 ? 89.0 : -89.0,
                };
                $dx = $netX > 0 ? 89.0 - $x : $x + 89.0;
                $dist = sqrt($dx * $dx + $y * $y);
                $angle = $dx > 0 ? rad2deg(atan(abs($y) / $dx)) : 90.0;

                // situationCode: away goalie, away skaters, home skaters, home goalie.
                $sc = str_pad((string) ($play['situationCode'] ?? '1551'), 4, '0', STR_PAD_LEFT);
                $ownSk = (int) ($isHome ? $sc[2] : $sc[1]);
                $oppSk = (int) ($isHome ? $sc[1] : $sc[2]);
                $oppGoalieIn = (int) ($isHome ? $sc[0] : $sc[3]) === 1;

                $shotType = (string) ($d['shotType'] ?? 'wrist');
                $features = [
                    'dist'      => round($dist, 2),
                    'angle'     => round($angle, 2),
                    'snap'      => $shotType === 'snap' ? 1.0 : 0.0,
                    'slap'      => $shotType === 'slap' ? 1.0 : 0.0,
                    'backhand'  => $shotType === 'backhand' ? 1.0 : 0.0,
                    'tip'       => $shotType === 'tip-in' ? 1.0 : 0.0,
                    'deflected' => $shotType === 'deflected' ? 1.0 : 0.0,
                    'wrap'      => $shotType === 'wrap-around' ? 1.0 : 0.0,
                    'other'     => in_array($shotType, ['wrist', 'snap', 'slap', 'backhand', 'tip-in', 'deflected', 'wrap-around'], true) ? 0.0 : 1.0,
                    'rebound'   => 0.0,
                    'rush'      => 0.0,
                    'pp'        => $ownSk > $oppSk ? 1.0 : 0.0,
                    'sh'        => $ownSk < $oppSk ? 1.0 : 0.0,
                ];

                if ($prev !== null && $prev['period'] === $period) {
                    $gap = $t - $prev['t'];
                    if ($gap >= 0 && $gap <= 3 && $prev['shot'] && $prev['team'] === $team) {
                        $features['rebound'] = 1.0;
                    }
                    // Rush: the previous event was outside this attacking
                    // zone (beyond the blue line at |x| = 25) moments ago.
                    if ($gap >= 0 && $gap <= 4 && $prev['x'] !== null
                        && ($netX > 0 ? $prev['x'] < 25.0 : $prev['x'] > -25.0)) {
                        $features['rush'] = 1.0;
                    }
                }

                $shooter = (int) ($d['shootingPlayerId'] ?? $d['scoringPlayerId'] ?? 0);
                if ($shooter > 0) {
                    $out[] = [
                        'shooter'   => $shooter,
                        'goalie'    => (int) ($d['goalieInNetId'] ?? 0),
                        'goal'      => $type === 'goal' ? 1 : 0,
                        'empty_net' => ! $oppGoalieIn || empty($d['goalieInNetId']),
                        'features'  => $features,
                    ];
                }
            }

            if ($x !== null || in_array($type, ['blocked-shot', 'shot-on-goal', 'missed-shot', 'goal'], true)) {
                $prev = [
                    'period' => $period,
                    't'      => $t,
                    'x'      => $x,
                    'team'   => (int) ($d['eventOwnerTeamId'] ?? 0),
                    'shot'   => in_array($type, ['shot-on-goal', 'missed-shot', 'blocked-shot'], true),
                ];
            }
        }

        return $out;
    }

    private static function seconds(string $mmss): int
    {
        [$m, $s] = array_pad(explode(':', $mmss), 2, '0');
        return (int) $m * 60 + (int) $s;
    }
}
