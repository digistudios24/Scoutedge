<?php

declare(strict_types=1);

namespace App\Dtos;

/**
 * Vegas-implied run/point total for a single game, derived from the
 * published over/under and spread. This is THE anchor signal pros use
 * for HR/TD-prop EV: a hitter on a team implied for 6.2 runs has ~2x
 * the HR expectancy of one on a team implied for 3.8, regardless of
 * how their solo profile grades.
 *
 * The math is straight arithmetic on the two published numbers:
 *
 *   home_implied = (total / 2) - (spread_home / 2)   // fav's spread is negative
 *   away_implied = (total / 2) + (spread_home / 2)
 *
 * Any of `total`, `spread_home`, `home_implied`, `away_implied` may be
 * null if the book hasn't posted a line yet (early morning / MNF hours
 * before kickoff / minor-league promotion games).
 */
final class VegasImplied
{
    public function __construct(
        public readonly ?float $total,
        public readonly ?float $spread_home,
        public readonly ?float $home_implied,
        public readonly ?float $away_implied,
    ) {}

    /**
     * The implied total for the named team code. Falls back to null when
     * the code doesn't match either side (unknown team) or when the
     * upstream feed didn't have a line for the game.
     */
    public function impliedFor(string $teamCode, string $homeCode, string $awayCode): ?float
    {
        $code = strtoupper($teamCode);
        if ($code === strtoupper($homeCode)) {
            return $this->home_implied;
        }
        if ($code === strtoupper($awayCode)) {
            return $this->away_implied;
        }
        return null;
    }

    /**
     * Coarse "heat" tier for the UI chip. Anchored on the historical MLB
     * team-implied distribution: median ~4.4, 75th ~5.1, 90th ~5.8. NFL
     * team totals live 17-30; we use the same tier boundaries scaled by
     * ~5x (via the sport arg) so both sports land in the same 3-color
     * chip vocabulary.
     */
    public static function heatTier(?float $implied, string $sport = 'mlb'): string
    {
        if ($implied === null) {
            return 'unknown';
        }
        // NHL team totals run ~2.5-4.0 goals; hot ≥ 3.5, warm ≥ 2.9.
        [$hot, $warm] = match ($sport) {
            'nfl'   => [27.5, 22.0],
            'nhl'   => [3.5, 2.9],
            default => [5.5, 4.5], // mlb
        };
        if ($implied >= $hot) {
            return 'hot';
        }
        if ($implied >= $warm) {
            return 'warm';
        }
        return 'cool';
    }
}
