<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * Opposing-goalie matchup context — the single most predictive signal
 * for an NHL anytime-goal prop. Starting goalie identity usually posts
 * ~2-3 hours before puck drop so the slate service pulls the most
 * recent known starter per team.
 *
 *   · nhlId         — StatsAPI goalie id (null when starter unknown)
 *   · name          — display name ("Igor Shesterkin" etc.)
 *   · savePct       — season save % (.900, .915 …)
 *   · goalsAgainst  — season GAA (goals allowed per 60)
 *   · tag           — ATTACK / TARGET / NEUTRAL / AVOID
 *                       ATTACK  : sv% ≤ .895 (soft, chased for goals)
 *                       TARGET  : .896 - .905
 *                       NEUTRAL : .906 - .919
 *                       AVOID   : ≥ .920 (elite, bets fade)
 */
final class GoalieContext implements Wireable
{
    public function __construct(
        public readonly ?int $nhlId,
        public readonly ?string $name,
        public readonly ?float $savePct,
        public readonly ?float $goalsAgainst,
        public readonly string $tag = 'NEUTRAL',
    ) {}

    public static function tagFor(?float $savePct): string
    {
        if ($savePct === null) {
            return 'NEUTRAL';
        }
        return match (true) {
            $savePct <= 0.895  => 'ATTACK',
            $savePct <= 0.905  => 'TARGET',
            $savePct >= 0.920  => 'AVOID',
            default            => 'NEUTRAL',
        };
    }

    public function toLivewire(): array
    {
        return [
            'nhlId'        => $this->nhlId,
            'name'         => $this->name,
            'savePct'      => $this->savePct,
            'goalsAgainst' => $this->goalsAgainst,
            'tag'          => $this->tag,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            nhlId:        isset($value['nhlId']) ? (int) $value['nhlId'] : null,
            name:         $value['name'] ?? null,
            savePct:      isset($value['savePct']) ? (float) $value['savePct'] : null,
            goalsAgainst: isset($value['goalsAgainst']) ? (float) $value['goalsAgainst'] : null,
            tag:          (string) ($value['tag'] ?? 'NEUTRAL'),
        );
    }
}
