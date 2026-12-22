<?php

declare(strict_types=1);

namespace App\Dtos;

/**
 * Shot-quality and matchup inputs for one skater on tonight's slate,
 * sourced from MoneyPuck. Every field is nullable; GoalScoreService skips
 * the matching row when a value is missing.
 */
final class NhlAdvancedContext
{
    public function __construct(
        public readonly ?int $gamesPlayed = null,
        public readonly ?float $hdShotsPerGame = null,
        public readonly ?float $ixgPerGame = null,
        public readonly ?float $goalsAboveExpected = null,
        public readonly ?float $ppGoalShare = null,
        public readonly ?float $ppToiPerGame = null,
        public readonly ?float $ozsPct = null,
        public readonly ?float $oppXgaPerGame = null,
        public readonly ?float $oppPkMinPerGame = null,
        public readonly ?float $oppPkXgaPer60 = null,
        public readonly ?float $gamePace = null,
        public readonly ?float $goalieGsaxPerGame = null,
        public readonly ?float $goalieHdSv = null,
        public readonly ?float $goalieLdMdSv = null,
        public readonly ?bool $skaterTeamBackToBack = null,
        /** @var array<string, float> */
        public readonly array $league = [],
    ) {}
}
