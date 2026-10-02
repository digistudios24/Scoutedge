<?php

declare(strict_types=1);

namespace App\Services\Correlation;

/**
 * CorrelationService — walks the current NFL slate and surfaces player
 * pairs that correlate statistically for same-game betting stacks.
 *
 * Correlation that matters for prop stacking:
 *   · QB + his own top WR / TE (positive) — if the QB throws for
 *     yards/TDs, usually one skill player gets them. Fade splits are
 *     low; a book pricing them independently leaves EV on the table.
 *   · Opposing RB + opposing RB (negative) — one team gets positive
 *     game script, the other doesn't. Avoid stacking across teams.
 *
 * This v1 surfaces the positive stacks (QB + top WR/TE on same team).
 * MLB stacks (hitter + opposing pitcher's K prop) and NHL (linemate
 * stacks) are harder without additional data, so skipped for now.
 */
final class CorrelationService
{
    /**
     * Return an array of same-game QB+skill-player stacks ranked by
     * their combined score.
     *
     * Format per stack:
     *   [
     *     'game'         => "KC @ BUF",
     *     'qb'           => <qb player row>,
     *     'target'       => <wr/te player row>,
     *     'combined'     => avg(qb.score, target.score),
     *     'reason'       => 'Same team · QB1 + WR1',
     *   ]
     *
     * @param  array<int, array<string, mixed>>  $nflSlate
     * @return array<int, array<string, mixed>>
     */
    public function nflSameGameStacks(array $nflSlate, int $limit = 5): array
    {
        $stacks = [];

        foreach ($nflSlate as $game) {
            $players = is_array($game['players'] ?? null) ? $game['players'] : [];
            if ($players === []) {
                continue;
            }
            $home = (string) ($game['home_team'] ?? '');
            $away = (string) ($game['away_team'] ?? '');

            // Partition by team.
            $byTeam = [];
            foreach ($players as $p) {
                if (! is_array($p)) continue;
                $team = strtoupper((string) ($p['team'] ?? ''));
                if ($team === '') continue;
                $byTeam[$team][] = $p;
            }

            // For each team, find the QB and top receiver.
            foreach ($byTeam as $team => $teamPlayers) {
                $qb = null;
                $bestTarget = null;
                $bestTargetScore = -1;

                foreach ($teamPlayers as $p) {
                    $pos = strtoupper((string) ($p['position'] ?? ''));
                    $score = (int) ($p['tdScore']['score'] ?? 0);
                    if ($pos === 'QB' && $qb === null) {
                        $qb = $p;
                    } elseif (in_array($pos, ['WR', 'TE'], true) && $score > $bestTargetScore) {
                        $bestTarget = $p;
                        $bestTargetScore = $score;
                    }
                }

                if ($qb === null || $bestTarget === null) {
                    continue;
                }

                $qbScore = (int) ($qb['tdScore']['score'] ?? 0);
                $tgtScore = (int) ($bestTarget['tdScore']['score'] ?? 0);
                if ($qbScore <= 0 || $tgtScore <= 0) {
                    continue;
                }

                $combined = (int) round(($qbScore + $tgtScore) / 2);
                $opponent = $team === strtoupper($home) ? $away : $home;

                $stacks[] = [
                    'game'      => $team.' vs '.$opponent,
                    'qb'        => $qb,
                    'target'    => $bestTarget,
                    'combined'  => $combined,
                    'reason'    => strtoupper((string) ($bestTarget['position'] ?? '')) === 'TE'
                                    ? 'Same team · QB1 + top TE'
                                    : 'Same team · QB1 + top WR',
                ];
            }
        }

        usort($stacks, fn ($a, $b) => (int) $b['combined'] <=> (int) $a['combined']);
        return array_slice($stacks, 0, $limit);
    }
}
