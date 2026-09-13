<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * MlbMatchupContext — tonight's opponent-pitcher / park context for one MLB
 * flag, in the exact shape the matchup panel renders.
 *
 * This is a *presentation* DTO. The service that produces it (MlbMatchupService)
 * owns every API-shape decision; the view echoes values and never re-computes.
 *
 * Field notes:
 *   · opponent_team_abbr — 2- or 3-letter code as MLB StatsAPI reports it,
 *     e.g. "NYY", "LAD". Never empty on a valid context (used in the header).
 *   · starter_name — display name of tonight's probable starter, or null when
 *     no starter has been announced yet.
 *   · starter_hand — the pitcher's throwing hand ('L' | 'R'), null when
 *     StatsAPI does not carry it (rare, but keep the flag form working).
 *   · pitch_mix — up to 4 rows, {pitch, usage_pct}. `pitch` is normalised to
 *     one of Fastball / Slider / Changeup / Curveball; every StatsAPI pitch
 *     type maps into one of these buckets so the panel's four bars have a
 *     fixed vocabulary. Usage % is 0..100 and MAY not sum to 100 (buckets
 *     the panel does not render are dropped from the sum).
 *   · season_hr9 — HR per 9 IP over the season, or null when the pitcher has
 *     no IP yet (rookie, spring-training call-up).
 *   · l4_hr9 — HR per 9 IP over the pitcher's last 4 starts. Null when the
 *     StatsAPI gameLog carries fewer than 1 IP across recent starts.
 *   · vs_lhb / vs_rhb — split stats vs left-/right-handed batters. Each is a
 *     compact array of pre-formatted strings the view can echo directly.
 *   · park_hr_index — the home team's park HR index, 100 = neutral. Sourced
 *     from MlbStadiums::parkHrIndex(); tune values on that row, not here.
 *
 * Implements Livewire\Wireable so a component can hold a public property of
 * this type across requests — Livewire needs (toLivewire / fromLivewire) to
 * (de)hydrate custom objects, otherwise it refuses to serialise them.
 */
final class MlbMatchupContext implements Wireable
{
    /**
     * @param  array<int, array{pitch: string, usage_pct: float}>  $pitch_mix
     * @param  array<string, string>|null  $vs_lhb
     * @param  array<string, string>|null  $vs_rhb
     */
    public function __construct(
        public readonly string $opponent_team_abbr,
        public readonly ?string $starter_name,
        public readonly ?string $starter_hand,
        public readonly array $pitch_mix,
        public readonly ?float $season_hr9,
        public readonly ?float $l4_hr9,
        public readonly ?array $vs_lhb,
        public readonly ?array $vs_rhb,
        public readonly int $park_hr_index,
    ) {
    }

    /**
     * True when the L4 HR/9 is meaningfully worse than the season baseline
     * (≥ 0.30 HR/9 delta). "Worse for the pitcher" = "opportunity for the
     * hitter", so the view flips a green delta triangle when this is true.
     */
    public function l4WorseThanSeason(): bool
    {
        if ($this->season_hr9 === null || $this->l4_hr9 === null) {
            return false;
        }

        return ($this->l4_hr9 - $this->season_hr9) >= 0.30;
    }

    /**
     * Convert the DTO into a plain array Livewire can JSON-encode on the
     * outgoing snapshot.
     *
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'opponent_team_abbr' => $this->opponent_team_abbr,
            'starter_name'       => $this->starter_name,
            'starter_hand'       => $this->starter_hand,
            'pitch_mix'          => $this->pitch_mix,
            'season_hr9'         => $this->season_hr9,
            'l4_hr9'             => $this->l4_hr9,
            'vs_lhb'             => $this->vs_lhb,
            'vs_rhb'             => $this->vs_rhb,
            'park_hr_index'      => $this->park_hr_index,
        ];
    }

    /**
     * Rebuild the DTO from Livewire's stored snapshot. Missing keys fall
     * back to safe empty defaults so a truncated payload still reconstructs
     * a valid object rather than throwing.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $mix = is_array($v['pitch_mix'] ?? null) ? $v['pitch_mix'] : [];
        // Coerce each row into the {pitch, usage_pct} shape the view expects.
        $normalisedMix = [];
        foreach ($mix as $row) {
            if (! is_array($row)) {
                continue;
            }
            $normalisedMix[] = [
                'pitch'     => (string) ($row['pitch'] ?? ''),
                'usage_pct' => (float)  ($row['usage_pct'] ?? 0.0),
            ];
        }

        $vsLhb = $v['vs_lhb'] ?? null;
        $vsRhb = $v['vs_rhb'] ?? null;

        return new self(
            opponent_team_abbr: (string) ($v['opponent_team_abbr'] ?? ''),
            starter_name:       isset($v['starter_name']) ? (string) $v['starter_name'] : null,
            starter_hand:       isset($v['starter_hand']) ? (string) $v['starter_hand'] : null,
            pitch_mix:          $normalisedMix,
            season_hr9:         isset($v['season_hr9']) && is_numeric($v['season_hr9']) ? (float) $v['season_hr9'] : null,
            l4_hr9:             isset($v['l4_hr9']) && is_numeric($v['l4_hr9']) ? (float) $v['l4_hr9'] : null,
            vs_lhb:             is_array($vsLhb) ? array_map('strval', $vsLhb) : null,
            vs_rhb:             is_array($vsRhb) ? array_map('strval', $vsRhb) : null,
            park_hr_index:      (int) ($v['park_hr_index'] ?? 100),
        );
    }
}
