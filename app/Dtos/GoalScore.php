<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NHL anytime-goal composite score. Mirrors HrScore / TdScore.
 *
 *  · score (0-100) — composite grade
 *  · tier          — elite / target / watch / avoid
 *  · medal         — gold/silver/bronze/... when the pick lands on the
 *                    cross-slate podium (nullable until medals assigned)
 *  · recentGoals   — goals in L5 games (fetched by NhlRecentFormService)
 *  · shotsPerGame  — season shots per game, the single best volume
 *                    predictor for an anytime-goal prop
 *  · goalieTag     — opposing-goalie matchup tag
 *                      ATTACK  : weak goalie (sv% ≤ .895)
 *                      TARGET  : below-avg (.896-.905)
 *                      NEUTRAL : average
 *                      AVOID   : elite (sv% ≥ .920)
 *  · ppRole        — PP1 / PP2 / none — power play usage drives goals
 *  · breakdown     — human-readable modifiers that fired (for the drawer)
 */
final class GoalScore implements Wireable
{
    public function __construct(
        public readonly int $score,
        public readonly string $tier,
        public readonly ?string $medal = null,
        public readonly ?int $recentGoals = null,
        public readonly ?float $shotsPerGame = null,
        public readonly string $goalieTag = 'NEUTRAL',
        public readonly ?string $ppRole = null,
        public readonly array $breakdown = [],
    ) {}

    public function withMedal(?string $medal): self
    {
        return new self(
            score:        $this->score,
            tier:         $this->tier,
            medal:        $medal,
            recentGoals:  $this->recentGoals,
            shotsPerGame: $this->shotsPerGame,
            goalieTag:    $this->goalieTag,
            ppRole:       $this->ppRole,
            breakdown:    $this->breakdown,
        );
    }

    public function toLivewire(): array
    {
        return [
            'score'        => $this->score,
            'tier'         => $this->tier,
            'medal'        => $this->medal,
            'recentGoals'  => $this->recentGoals,
            'shotsPerGame' => $this->shotsPerGame,
            'goalieTag'    => $this->goalieTag,
            'ppRole'       => $this->ppRole,
            'breakdown'    => $this->breakdown,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            score:        (int) ($value['score'] ?? 0),
            tier:         (string) ($value['tier'] ?? 'watch'),
            medal:        $value['medal'] ?? null,
            recentGoals:  isset($value['recentGoals']) ? (int) $value['recentGoals'] : null,
            shotsPerGame: isset($value['shotsPerGame']) ? (float) $value['shotsPerGame'] : null,
            goalieTag:    (string) ($value['goalieTag'] ?? 'NEUTRAL'),
            ppRole:       $value['ppRole'] ?? null,
            breakdown:    is_array($value['breakdown'] ?? null) ? $value['breakdown'] : [],
        );
    }
}
