<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NhlPowerPlayUnits — the two most-likely PP forward/defense units a team
 * will deploy tonight, plus a shared on-ice scoring-rate proxy for each
 * unit so the slate card can flag whether PP1 is hot and worth leaning
 * into for anytime-goal props.
 *
 * Rudebets prices individual players; PP goal rate is one of the
 * largest sources of NHL scoring and the public market lags line-shuffle
 * promotions by 2–3 games. Surfacing the TEAM-level unit context lets a
 * player who happens to carry a nominal PP2 role on an elite power play
 * now reads correctly in the UI (good unit > nominal PP2 tag).
 *
 * =============================================================================
 * DATA-SOURCE HONESTY NOTE
 * =============================================================================
 * NHL's public api-web endpoints do NOT ship true PP on-ice xG for each
 * unit. The /v1/player/{id}/landing surface only exposes each skater's
 * season power-play TOI and season xG; nothing joins skaters into a
 * PP-trio-on-ice aggregate.
 *
 * NhlPowerPlayUnitsService therefore DEGRADES to a per-unit proxy
 * computed from the unit members' INDIVIDUAL season xG rates — same
 * mean-based pattern NhlLineChemistryService uses for 5v5 trios:
 *
 *     unitXgPer60 ≈ sum(xg_per_game of the unit's players) * 3.0
 *
 * The ×3 factor converts per-game xG into a per-60 estimate (same TOI
 * factor NhlLineChemistryService uses for its 5v5 trio proxy, so the
 * two numbers read on the same scale). The absolute magnitude is
 * noisier than real PP on-ice xG but preserves ORDERING between a hot
 * top unit and a cold one, which is the only thing the strip tag
 * (HOT / NEUTRAL / COLD) communicates.
 *
 * Every DTO carries sourceLabel = "proxy · unit xG per 60 (mean-based)"
 * so the strip renders a " · proxy" eyebrow suffix (consistent with
 * NhlLineChemistry's drawer treatment and the NFL honesty labels on
 * usage trend + defense EPA).
 * =============================================================================
 *
 * Fields:
 *   · pp1  — ordered list of unit members, shape:
 *            [ ['nhl_id' => int, 'name' => string, 'position' => string,
 *               'pp_toi_seconds' => float|null, 'xg_per_game' => float|null], ... ]
 *            Top 3 forwards by season PP TOI/game + top 1 D by same.
 *   · pp2  — same shape; next 3 forwards + next 1 D.
 *   · pp1XgPer60 / pp2XgPer60 — the proxy on-ice xG per 60 for each unit.
 *   · pp1Tag / pp2Tag — 'HOT' | 'NEUTRAL' | 'COLD' per unit; thresholds
 *                        live on the service.
 *   · sourceLabel — "proxy · unit xG per 60 (mean-based)". The strip
 *                    reads str_starts_with($label, 'proxy') to render
 *                    the " · proxy" eyebrow suffix.
 */
final class NhlPowerPlayUnits implements Wireable
{
    /**
     * @param  array<int, array<string, mixed>>  $pp1
     * @param  array<int, array<string, mixed>>  $pp2
     */
    public function __construct(
        public readonly array $pp1,
        public readonly array $pp2,
        public readonly float $pp1XgPer60,
        public readonly float $pp2XgPer60,
        public readonly string $pp1Tag,
        public readonly string $pp2Tag,
        public readonly string $sourceLabel,
    ) {}

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'pp1'          => $this->pp1,
            'pp2'          => $this->pp2,
            'pp1XgPer60'   => $this->pp1XgPer60,
            'pp2XgPer60'   => $this->pp2XgPer60,
            'pp1Tag'       => $this->pp1Tag,
            'pp2Tag'       => $this->pp2Tag,
            'sourceLabel'  => $this->sourceLabel,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            pp1:         is_array($v['pp1'] ?? null) ? array_values($v['pp1']) : [],
            pp2:         is_array($v['pp2'] ?? null) ? array_values($v['pp2']) : [],
            pp1XgPer60:  isset($v['pp1XgPer60']) ? (float) $v['pp1XgPer60'] : 0.0,
            pp2XgPer60:  isset($v['pp2XgPer60']) ? (float) $v['pp2XgPer60'] : 0.0,
            pp1Tag:      (string) ($v['pp1Tag']      ?? 'NEUTRAL'),
            pp2Tag:      (string) ($v['pp2Tag']      ?? 'NEUTRAL'),
            sourceLabel: (string) ($v['sourceLabel'] ?? ''),
        );
    }
}
