<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NBA First-Basket composite score. Mirrors HrScore / TdScore / GoalScore
 * in shape so the Today Livewire layer can treat all four sports with
 * the same card + drawer code paths.
 *
 *  · score (0-100)             — composite grade
 *  · tier                      — elite / target / watch / avoid
 *  · medal                     — gold / silver / bronze / ... — stamped by
 *                                the slate assembler after cross-game sort
 *  · firstBasketProbPercent    — modeled probability that THIS player
 *                                scores the GAME's first basket. Rough
 *                                heuristic layer on top of the composite
 *                                — see NbaScoreService docblock for the
 *                                honest proxy label.
 *  · twentyPointProb           — modeled probability that THIS player
 *                                clears the 20+ points threshold (over
 *                                19.5). Secondary surface — rendered
 *                                alongside the primary first-basket %.
 *  · startingLineup            — true when the player is a rotation
 *                                starter (top-5 by MPG on the team). ESPN
 *                                doesn't publish confirmed lineups until
 *                                ~15 min before tip; we treat all
 *                                probable starters as eligible.
 *  · breakdown                 — human-readable rows the drawer renders.
 *                                Each entry = ['label','detail','delta']
 *                                matching the NHL / MLB / NFL contract.
 */
final class NbaScore implements Wireable
{
    public function __construct(
        public readonly int $score,
        public readonly string $tier,
        public readonly ?string $medal = null,
        public readonly ?float $firstBasketProbPercent = null,
        public readonly ?float $twentyPointProb = null,
        public readonly bool $startingLineup = false,
        public readonly array $breakdown = [],
    ) {}

    public function withMedal(?string $medal): self
    {
        return new self(
            score:                  $this->score,
            tier:                   $this->tier,
            medal:                  $medal,
            firstBasketProbPercent: $this->firstBasketProbPercent,
            twentyPointProb:        $this->twentyPointProb,
            startingLineup:         $this->startingLineup,
            breakdown:              $this->breakdown,
        );
    }

    public function toLivewire(): array
    {
        return [
            'score'                  => $this->score,
            'tier'                   => $this->tier,
            'medal'                  => $this->medal,
            'firstBasketProbPercent' => $this->firstBasketProbPercent,
            'twentyPointProb'        => $this->twentyPointProb,
            'startingLineup'         => $this->startingLineup,
            'breakdown'              => $this->breakdown,
        ];
    }

    public static function fromLivewire($value): self
    {
        return new self(
            score:                  (int) ($value['score'] ?? 0),
            tier:                   (string) ($value['tier'] ?? 'watch'),
            medal:                  $value['medal'] ?? null,
            firstBasketProbPercent: isset($value['firstBasketProbPercent']) ? (float) $value['firstBasketProbPercent'] : null,
            twentyPointProb:        isset($value['twentyPointProb']) ? (float) $value['twentyPointProb'] : null,
            startingLineup:         (bool) ($value['startingLineup'] ?? false),
            breakdown:              is_array($value['breakdown'] ?? null) ? $value['breakdown'] : [],
        );
    }
}
