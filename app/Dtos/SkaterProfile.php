<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * Season-level NHL skater profile — the raw numbers GoalScoreService
 * multiplies to produce the anytime-goal score. Mirrors BatterProfile
 * (MLB) + NflRecentForm (NFL) in shape and intent.
 *
 *   · nhlId        — StatsAPI player id
 *   · name         — display name
 *   · team         — three-letter abbr (e.g. "TOR", "VGK")
 *   · position     — "C" / "L" / "R" / "D" (G filtered out upstream)
 *   · goalsPerGame — season goals / game played
 *   · shotsPerGame — season shots / game played — strongest volume
 *                    predictor for anytime-goal
 *   · ppTime       — power-play TOI / game in seconds; derived into a
 *                    ppRole (PP1 / PP2 / none) by the scorer
 *   · gamesPlayed  — denominator for the per-game rates
 *   · xgPerGame    — rolling expected goals / game (shot quality × volume).
 *                    Null when NHL StatsAPI doesn't ship xG for this
 *                    season / player yet — treat as "unknown", not zero.
 *   · xgPerShot    — xG per shot taken; isolates shot quality from volume.
 *                    Null when upstream doesn't expose it.
 *   · xgSampleGames— games counted in the xG rolling window (gate the
 *                    drawer tiles on >= 5 so single-game noise doesn't
 *                    leak into the UI).
 */
final class SkaterProfile implements Wireable
{
    public function __construct(
        public readonly int $nhlId,
        public readonly string $name,
        public readonly string $team,
        public readonly string $position,
        public readonly ?float $goalsPerGame,
        public readonly ?float $shotsPerGame,
        public readonly ?float $ppTime,
        public readonly int $gamesPlayed,
        public readonly ?string $headshot = null,
        public readonly ?float $xgPerGame = null,
        public readonly ?float $xgPerShot = null,
        public readonly ?int $xgSampleGames = null,
        /** @var array<int, string> Y-m-d dates of his last five games, newest first */
        public readonly array $recentGameDates = [],
    ) {}

    public function toLivewire(): array
    {
        return [
            'nhlId'         => $this->nhlId,
            'name'          => $this->name,
            'team'          => $this->team,
            'position'      => $this->position,
            'goalsPerGame'  => $this->goalsPerGame,
            'shotsPerGame'  => $this->shotsPerGame,
            'ppTime'        => $this->ppTime,
            'gamesPlayed'   => $this->gamesPlayed,
            'headshot'      => $this->headshot,
            'xgPerGame'     => $this->xgPerGame,
            'xgPerShot'     => $this->xgPerShot,
            'xgSampleGames' => $this->xgSampleGames,
            'recentGameDates' => $this->recentGameDates,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            nhlId:         (int) ($value['nhlId'] ?? 0),
            name:          (string) ($value['name'] ?? ''),
            team:          (string) ($value['team'] ?? ''),
            position:      (string) ($value['position'] ?? ''),
            goalsPerGame:  isset($value['goalsPerGame']) ? (float) $value['goalsPerGame'] : null,
            shotsPerGame:  isset($value['shotsPerGame']) ? (float) $value['shotsPerGame'] : null,
            ppTime:        isset($value['ppTime']) ? (float) $value['ppTime'] : null,
            gamesPlayed:   (int) ($value['gamesPlayed'] ?? 0),
            headshot:      $value['headshot'] ?? null,
            xgPerGame:     isset($value['xgPerGame']) ? (float) $value['xgPerGame'] : null,
            xgPerShot:     isset($value['xgPerShot']) ? (float) $value['xgPerShot'] : null,
            xgSampleGames: isset($value['xgSampleGames']) ? (int) $value['xgSampleGames'] : null,
            recentGameDates: is_array($value['recentGameDates'] ?? null) ? $value['recentGameDates'] : [],
        );
    }
}
