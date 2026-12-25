<?php

declare(strict_types=1);

namespace App\Dtos;

/**
 * Role, environment and matchup inputs for one NFL skill player, built
 * by NflTodaySlateService from nflverse usage, Vegas, kickoff weather and
 * the opponent injury report. Every field is nullable; TdScoreService
 * skips the matching row when a value is missing.
 */
final class NflAdvancedContext
{
    public function __construct(
        public readonly ?int $gamesPlayed = null,
        public readonly ?float $wopr = null,
        public readonly ?float $targetShare = null,
        public readonly ?float $targetShareL3 = null,
        public readonly ?float $carryShare = null,
        public readonly ?float $carryShareL3 = null,
        public readonly ?float $oppShare = null,
        public readonly ?float $oppShareL3 = null,
        public readonly ?float $adot = null,
        public readonly ?float $targetsPerGame = null,
        public readonly ?float $teamPlaysPerGame = null,
        public readonly ?float $oppPlaysPerGame = null,
        public readonly ?float $teamRushEpa = null,
        public readonly ?float $oppRushEpaAllowed = null,
        public readonly ?float $teamImpliedPoints = null,
        public readonly ?float $teamSpread = null,
        public readonly ?float $windMph = null,
        public readonly ?float $precipMm = null,
        public readonly int $oppKeyDbsOut = 0,
        public readonly float $vacatedTargetShare = 0.0,
        public readonly float $vacatedCarryShare = 0.0,
        public readonly string $vacatedFrom = '',
        /** @var array<string, float> */
        public readonly array $league = [],
    ) {}
}
