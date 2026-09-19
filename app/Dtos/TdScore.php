<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * TdScore — the NFL Anytime-TD composite score for a single player on the
 * /today slate. Mirrors HrScore's shape and role for the NFL surface so the
 * blade / drawer components can render TD picks with the same helper they
 * already use for MLB HR picks.
 *
 * Produced by TdScoreService::compute() by starting from a position base
 * rate (RB 40, WR 32, TE 24, QB 18 — rushing TDs only for QB) and layering
 * signed integer lifts for opponent defense, recent form (last-3-game TDs),
 * home advantage, and game-script fit. The final score is clamped to
 * [0, 100] and bucketed into a UI-friendly tier so the blade can render
 * "elite" / "target" / "watch" / "avoid" pills without knowing the
 * thresholds.
 *
 * Medal ('gold' | 'silver' | 'bronze') is a RANKING artefact — TdScoreService
 * always leaves it null. The caller (NflTodaySlateService — Agent 2) sorts
 * every scored player across the slate and rebuilds the top-3 TdScores with
 * the medal populated. That keeps medals scarce and unambiguous.
 *
 * defenseTag summarises `opponentDefRank` into an action word ("ATTACK" the
 * defense, TDs are on the table; "AVOID" — this defense suppresses TDs to
 * the position). Null upstream rank collapses to 'NEUTRAL' so the blade
 * always has a string to render.
 *
 * breakdown mirrors HrScore's modifier row shape so the /today view can
 * render a TD-score explanation with the same helper.
 *
 * Implements Wireable so a Livewire component can hold a TdScore on a
 * public property without Livewire refusing to serialize.
 */
final class TdScore implements Wireable
{
    /**
     * @param  int                                              $score            0-100 composite (parallel to HrScore)
     * @param  string                                           $tier             'elite' (85+) | 'target' (70-84) | 'watch' (50-69) | 'avoid' (<50)
     * @param  ?string                                          $medal            null | 'gold' | 'silver' | 'bronze'. Assigned by the slate service, never here.
     * @param  ?int                                             $recentTd         TDs in last 3 games (small NFL sample), null if unknown
     * @param  ?int                                             $opponentDefRank  Opponent's TDs-allowed rank vs this position (1 = worst defense, 32 = best)
     * @param  string                                           $defenseTag       'ATTACK' (rank 1-10 = worst defense) | 'TARGET' (11-15) | 'NEUTRAL' (16-21) | 'AVOID' (rank 22-32 = best defense)
     * @param  array<int, array{label: string, delta: float}>   $breakdown        Ordered lift rows applied on top of the position base rate, same shape as HrScore.
     */
    public function __construct(
        public readonly int $score,
        public readonly string $tier,
        public readonly ?string $medal = null,
        public readonly ?int $recentTd = null,
        public readonly ?int $opponentDefRank = null,
        public readonly string $defenseTag = 'NEUTRAL',
        public readonly array $breakdown = [],
    ) {
    }

    /**
     * Rebuild a TdScore with a medal populated. Used by the slate service
     * after the whole-slate sort — the score service itself never populates
     * the medal directly.
     */
    public function withMedal(?string $medal): self
    {
        return new self(
            score:           $this->score,
            tier:            $this->tier,
            medal:           $medal,
            recentTd:        $this->recentTd,
            opponentDefRank: $this->opponentDefRank,
            defenseTag:      $this->defenseTag,
            breakdown:       $this->breakdown,
        );
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'score'           => $this->score,
            'tier'            => $this->tier,
            'medal'           => $this->medal,
            'recentTd'        => $this->recentTd,
            'opponentDefRank' => $this->opponentDefRank,
            'defenseTag'      => $this->defenseTag,
            'breakdown'       => $this->breakdown,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $recentTd = $v['recentTd'] ?? null;
        $rank     = $v['opponentDefRank'] ?? null;

        return new self(
            score:           (int) ($v['score'] ?? 0),
            tier:            (string) ($v['tier'] ?? 'avoid'),
            medal:           isset($v['medal']) && $v['medal'] !== null ? (string) $v['medal'] : null,
            recentTd:        $recentTd === null ? null : (int) $recentTd,
            opponentDefRank: $rank === null ? null : (int) $rank,
            defenseTag:      (string) ($v['defenseTag'] ?? 'NEUTRAL'),
            breakdown:       is_array($v['breakdown'] ?? null) ? $v['breakdown'] : [],
        );
    }
}
