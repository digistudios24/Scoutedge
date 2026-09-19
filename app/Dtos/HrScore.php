<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * HrScore — the propalytics-style composite HR score for a single hitter
 * on the /today slate.
 *
 * Produced by HrScoreService::compute() which scales the sport-agnostic
 * ProbabilityResult (0..1) to a 0..100 integer, then layers in per-batter
 * signal that the game-level probability formula ignores: last-10-games HR
 * count (recent form) and platoon OPS (batter L/R splits). The final score
 * is bucketed into a UI-friendly tier so the blade can render "elite" /
 * "target" / "watch" / "avoid" pills without knowing the thresholds.
 *
 * Medal ('gold' | 'silver' | 'bronze') is a RANKING artefact — HrScoreService
 * always leaves it null. The caller (TodaySlateService) flattens every
 * scored hitter across the full slate, sorts by score DESC, and rebuilds
 * the top-3 HrScores with the medal populated. That keeps medals scarce
 * and unambiguous (exactly three per slate, top-of-the-list only) instead
 * of every "elite"-tier hitter getting one.
 *
 * pitcherTag summarises the opposing pitcher's HR/9 into an action word
 * ("ATTACK" the pitcher, this HR is on the table; "AVOID" — he suppresses
 * the ball). Null upstream numbers collapse to 'NEUTRAL' so the blade
 * always has a string to render.
 *
 * breakdown mirrors ProbabilityResult's modifier row shape so the /today
 * view can render an HR-score explanation with the same helper it already
 * uses for the probability breakdown.
 *
 * Implements Wireable so a Livewire component can hold an HrScore on a
 * public property without Livewire refusing to serialize.
 */
final class HrScore implements Wireable
{
    /**
     * @param  int                                              $score      0-100 composite
     * @param  string                                           $tier       'elite' (85+) | 'target' (70-84) | 'watch' (50-69) | 'avoid' (<50)
     * @param  ?string                                          $medal      null | 'gold' | 'silver' | 'bronze' — assigned by RANKING (top 3 across the whole slate), never by the service itself; TodaySlateService assigns after sort.
     * @param  ?int                                             $recentHr   HR count over last 10 games, null if unknown
     * @param  ?float                                           $splitOps   OPS in the platoon-relevant split (batter vs opposing pitcher's hand)
     * @param  string                                           $pitcherTag 'ATTACK' | 'TARGET' | 'NEUTRAL' | 'AVOID'
     * @param  array<int, array{label: string, delta: float}>   $breakdown  Ordered lift rows applied on top of the base probability, same shape as ProbabilityResult modifier rows (without the rationale field).
     */
    public function __construct(
        public readonly int $score,
        public readonly string $tier,
        public readonly ?string $medal = null,
        public readonly ?int $recentHr = null,
        public readonly ?float $splitOps = null,
        public readonly string $pitcherTag = 'NEUTRAL',
        public readonly array $breakdown = [],
    ) {
    }

    /**
     * Rebuild an HrScore with a medal populated. Used by TodaySlateService
     * after the whole-slate sort — the service itself never populates the
     * medal directly.
     */
    public function withMedal(?string $medal): self
    {
        return new self(
            score:      $this->score,
            tier:       $this->tier,
            medal:      $medal,
            recentHr:   $this->recentHr,
            splitOps:   $this->splitOps,
            pitcherTag: $this->pitcherTag,
            breakdown:  $this->breakdown,
        );
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'score'      => $this->score,
            'tier'       => $this->tier,
            'medal'      => $this->medal,
            'recentHr'   => $this->recentHr,
            'splitOps'   => $this->splitOps,
            'pitcherTag' => $this->pitcherTag,
            'breakdown'  => $this->breakdown,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $recentHr = $v['recentHr'] ?? null;
        $splitOps = $v['splitOps'] ?? null;

        return new self(
            score:      (int) ($v['score'] ?? 0),
            tier:       (string) ($v['tier'] ?? 'avoid'),
            medal:      isset($v['medal']) && $v['medal'] !== null ? (string) $v['medal'] : null,
            recentHr:   $recentHr === null ? null : (int) $recentHr,
            splitOps:   $splitOps === null ? null : (float) $splitOps,
            pitcherTag: (string) ($v['pitcherTag'] ?? 'NEUTRAL'),
            breakdown:  is_array($v['breakdown'] ?? null) ? $v['breakdown'] : [],
        );
    }
}
