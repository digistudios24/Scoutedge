<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NhlLineChemistry — the trio a skater actually skates with, plus a
 * shared-ice scoring-rate proxy.
 *
 * Rudebets ships every NHL projection PER PLAYER, independently. In
 * hockey a skater's output is largely driven by WHO ELSE they're on
 * the ice with — a 3rd-line C on a cold line under-produces his own
 * numbers; a 2nd-line W promoted to the top line over-produces. The
 * public pool reprices slowly; linemate xG with context catches those
 * single-game promotions before the market moves.
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * NHL's public api-web endpoints do NOT ship true 5v5 on-ice xG for
 * trios. The boxscore surface only exposes each skater's own line
 * number for the game and their per-player stats; nothing joins them
 * into an on-ice-together-while-trio aggregate.
 *
 * NhlLineChemistryService therefore DEGRADES to a proxy computed from
 * the three skaters' INDIVIDUAL xG rates on the most-recent completed
 * boxscore for the player's team:
 *
 *     sharedXgPer60 ≈ sum(xg_per_game of the three skaters) * 3.0
 *
 * The ×3 factor converts per-game xG into a per-60 estimate at ~20
 * minutes of TOI, which is the regular workload for top-six forwards.
 * The result lands in the same 1.5..3.5 range public models publish
 * for real line-level xG/60, preserving the relative ordering between
 * a cold 4th line and a hot top-6 unit even if the absolute number is
 * noisy.
 *
 * Every proxy-derived DTO carries sourceLabel = "proxy · recent
 * linemate xG mean" so the drawer suffixes the eyebrow with " · proxy"
 * (same pattern NflUsageTrendService + NflDefenseEpaService + the
 * earlier NHL xG feature use). This is the right failure mode —
 * surface the compromise, don't hide it.
 * =============================================================================
 *
 * Fields:
 *   · linematesLabel  — human-readable chip body ("with McDavid + Draisaitl").
 *                        Null-ish when no linemates resolved; service
 *                        returns null entirely in that case so the drawer
 *                        hides the section.
 *   · sharedXgPer60   — proxy on-ice xG per 60 for the trio.
 *   · gamesTogether   — recent-window count of games the three skated as
 *                        a line (nullable — current implementation only
 *                        probes the most-recent boxscore, so the field is
 *                        either 1 or null and the drawer shows the sub-text
 *                        only when known).
 *   · chemistryTag    — 'ELITE' | 'STRONG' | 'NEUTRAL' | 'COLD'. Thresholds
 *                        are relative to sharedXgPer60; see service.
 *   · sourceLabel     — "proxy · recent linemate xG mean" today. The UI
 *                        reads str_starts_with($label, 'proxy') to append
 *                        the " · proxy" eyebrow suffix.
 */
final class NhlLineChemistry implements Wireable
{
    public function __construct(
        public readonly string $linematesLabel,
        public readonly float $sharedXgPer60,
        public readonly ?int $gamesTogether,
        public readonly string $chemistryTag,
        public readonly string $sourceLabel,
    ) {}

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'linematesLabel' => $this->linematesLabel,
            'sharedXgPer60'  => $this->sharedXgPer60,
            'gamesTogether'  => $this->gamesTogether,
            'chemistryTag'   => $this->chemistryTag,
            'sourceLabel'    => $this->sourceLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            linematesLabel: (string) ($v['linematesLabel'] ?? ''),
            sharedXgPer60:  (float)  ($v['sharedXgPer60']  ?? 0.0),
            gamesTogether:  isset($v['gamesTogether']) && $v['gamesTogether'] !== null
                                ? (int) $v['gamesTogether'] : null,
            chemistryTag:   (string) ($v['chemistryTag']   ?? 'NEUTRAL'),
            sourceLabel:    (string) ($v['sourceLabel']    ?? ''),
        );
    }
}
