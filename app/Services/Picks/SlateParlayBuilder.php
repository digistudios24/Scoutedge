<?php

declare(strict_types=1);

namespace App\Services\Picks;

use App\Support\MoneylineMath;
use Carbon\CarbonImmutable;

/**
 * One-leg-per-game parlays from a slate with insights attached. Shared by
 * the /today and /pick components (via BuildsGameParlays) and by the
 * track-record lock, so the public record locks exactly the parlay
 * subscribers see.
 */
final class SlateParlayBuilder
{
    /**
     * Slate players with an insight, grouped by game index, carrying the
     * indexes the drawer (flat) and the watch star (game, player) resolve
     * against.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array<int, array<int, array<string, mixed>>>
     */
    public static function rows(array $slate): array
    {
        $out = [];
        $flat = 0;
        foreach ($slate as $gi => $game) {
            foreach (is_array($game['players'] ?? null) ? $game['players'] : [] as $pi => $p) {
                if (is_array($p) && is_array($p['insight'] ?? null)) {
                    $out[$gi][] = $p + [
                        '_flatIndex'   => $flat,
                        '_gameIndex'   => $gi,
                        '_playerIndex' => $pi,
                        '_matchup'     => ($game['away_team'] ?? '').' @ '.($game['home_team'] ?? ''),
                        '_gameTime'    => (string) ($game['game_time'] ?? ''),
                        '_value'       => PickInsightService::legValue($p),
                    ];
                }
                $flat++;
            }
        }
        return $out;
    }

    /**
     * Every game with its best and runner-up leg, ranked by the best leg.
     *
     * @param  array<int, array<string, mixed>>  $slate
     * @return array{games: array<int, array{best: array<string, mixed>, alt: array<string, mixed>|null, started: bool}>, started: int}
     */
    public static function pool(array $slate, CarbonImmutable $now): array
    {
        $games = [];
        $started = 0;
        foreach (self::rows($slate) as $gi => $rows) {
            $isStarted = self::gameStarted($slate[$gi] ?? [], $now);
            usort($rows, static fn ($a, $b) => $b['_value'] <=> $a['_value']);
            if ($rows !== []) {
                $started += $isStarted ? 1 : 0;
                $games[] = ['best' => $rows[0], 'alt' => $rows[1] ?? null, 'started' => $isStarted];
            }
        }
        usort($games, static fn ($a, $b) => $b['best']['_value'] <=> $a['best']['_value']);

        return ['games' => $games, 'started' => $started];
    }

    /**
     * The 3- and 4-leg parlays: the games whose best leg is strongest.
     *
     * @param  array<int, array<string, mixed>>  $games  pool()['games']
     * @return array<int, array{games: array<int, array<string, mixed>>, prob: float, fair: string}>
     */
    public static function parlays(array $games): array
    {
        $out = [];
        foreach ([3, 4] as $n) {
            if (count($games) < $n) {
                continue;
            }
            $pick = array_slice($games, 0, $n);
            $prob = array_product(array_map(static fn ($g) => (float) $g['best']['insight']['prob'], $pick));
            $out[$n] = ['games' => $pick, 'prob' => $prob, 'fair' => MoneylineMath::probabilityToAmericanOdds(max(0.001, $prob))];
        }
        return $out;
    }

    /** Puck drop / kickoff of a slate game, or null when unknown. */
    public static function startTime(array $game): ?CarbonImmutable
    {
        $time = (string) ($game['game_time'] ?? '');
        $date = (string) ($game['game_date'] ?? '');
        if ($time === '' || $date === '') {
            return null;
        }
        try {
            return CarbonImmutable::parse("{$date} {$time}", config('app.timezone'));
        } catch (\Throwable) {
            return null;
        }
    }

    public static function gameStarted(array $game, CarbonImmutable $now): bool
    {
        $start = self::startTime($game);

        return $start !== null && $start->lte($now);
    }
}
