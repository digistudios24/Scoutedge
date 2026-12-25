<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * Season-level NBA player profile — the raw numbers NbaScoreService
 * multiplies to produce the First-Basket composite grade. Shares shape
 * intent with SkaterProfile (NHL) + NflRecentForm (NFL) so the slate
 * builder, scorer, and cache versioning all read as one system.
 *
 *   · nbaId          — ESPN athlete id (NBA has no league-wide stable id
 *                      like MLBAM; ESPN's is the one the headshot CDN
 *                      and the gamelog endpoint both honor).
 *   · name           — display name ("Luka Doncic")
 *   · team           — three-letter abbr ("DAL", "DEN")
 *   · position       — "G" / "F" / "C" (the broad grouping ESPN ships)
 *   · ppg            — season points per game
 *   · fgaPerGame     — season field-goal attempts per game; the single
 *                      strongest proxy for first-basket probability — a
 *                      starter with 18+ FGA controls early possessions.
 *   · minutesPerGame — rotation gate — anyone under 20 mpg almost never
 *                      scores the opening basket.
 *   · usageRate      — season usage % (percent of team possessions the
 *                      player uses while on-court). League average ~20%,
 *                      alphas push 30%+. Null when upstream doesn't
 *                      expose it — treat as "unknown", not zero.
 *   · isStarter      — v1 proxy: top-5 by minutes-per-game on the team's
 *                      current roster. ESPN doesn't ship a confirmed
 *                      starting lineup until ~15 min before tip, so this
 *                      is a rotation-based best effort flagged honestly
 *                      in the pick card.
 */
final class NbaPlayerProfile implements Wireable
{
    public function __construct(
        public readonly int $nbaId,
        public readonly string $name,
        public readonly string $team,
        public readonly string $position,
        public readonly ?float $ppg,
        public readonly ?float $fgaPerGame,
        public readonly ?float $minutesPerGame,
        public readonly ?float $usageRate,
        public readonly bool $isStarter = false,
        public readonly ?string $headshot = null,
        public readonly ?int $gamesPlayed = null,
    ) {}

    public function toLivewire(): array
    {
        return [
            'nbaId'          => $this->nbaId,
            'name'           => $this->name,
            'team'           => $this->team,
            'position'       => $this->position,
            'ppg'            => $this->ppg,
            'fgaPerGame'     => $this->fgaPerGame,
            'minutesPerGame' => $this->minutesPerGame,
            'usageRate'      => $this->usageRate,
            'isStarter'      => $this->isStarter,
            'headshot'       => $this->headshot,
            'gamesPlayed'    => $this->gamesPlayed,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            nbaId:          (int) ($value['nbaId'] ?? 0),
            name:           (string) ($value['name'] ?? ''),
            team:           (string) ($value['team'] ?? ''),
            position:       (string) ($value['position'] ?? ''),
            ppg:            isset($value['ppg']) ? (float) $value['ppg'] : null,
            fgaPerGame:     isset($value['fgaPerGame']) ? (float) $value['fgaPerGame'] : null,
            minutesPerGame: isset($value['minutesPerGame']) ? (float) $value['minutesPerGame'] : null,
            usageRate:      isset($value['usageRate']) ? (float) $value['usageRate'] : null,
            isStarter:      (bool) ($value['isStarter'] ?? false),
            headshot:       $value['headshot'] ?? null,
            gamesPlayed:    isset($value['gamesPlayed']) ? (int) $value['gamesPlayed'] : null,
        );
    }
}
