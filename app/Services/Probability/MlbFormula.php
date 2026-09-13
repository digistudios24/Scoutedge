<?php

namespace App\Services\Probability;

/**
 * MlbFormula — rule-based HR probability for an MLB flag (Phase 1).
 *
 * BR-019. Phase 1 assumes every MLB flag is an HR prop, so the base rate is
 * the league-average per-game HR probability for a starting-caliber hitter
 * (~12%). This is a knob: if we later split base rates per prop family (K,
 * SB, hits) we do it in `baseRate()` by branching on a prop-type column, not
 * by scattering constants across the codebase.
 *
 * The cap is 0.70 because empirically nobody carries a 70%+ same-game HR
 * probability — an engine that returned 90% would be exposing formula drift,
 * not a real read. The cap is a safety net, not a design goal.
 *
 * All lifts below are ORIGINAL to this app — additive percentage-point
 * bumps chosen by the founder from the SSOT factor list (BR-017). Tune them
 * here; do NOT copy magnitude tables from third-party services.
 */
class MlbFormula extends AbstractFormula
{
    protected function baseRate(): float
    {
        // League-average HR probability for a starting hitter in a single game.
        // Loose calibration point: MLB averages ~1.1 HR/team/game across ~9
        // batters, so ~12% is the "no-edge" prior before any factor speaks.
        return 0.12;
    }

    protected function cap(): float
    {
        // No single-game HR probability realistically exceeds 70% — the cap
        // prevents pathological stacks (all 8 factors true) from lying to the
        // user. If more factors are added later, revisit this ceiling.
        return 0.70;
    }

    protected function factorMap(): array
    {
        return [
            'platoon_advantage' => [
                'label' => 'Platoon advantage',
                'delta' => 0.03,
                'rationale' => 'A hitter with the handedness edge sees ~10-15% more HRs long-run; +3pp is a conservative single-game lift.',
            ],
            'pitcher_fb_rate_favorable' => [
                'label' => 'Fly-ball pitcher',
                'delta' => 0.03,
                'rationale' => 'High-FB% pitchers give up more HRs per contact — sluggers punish that profile.',
            ],
            'pitcher_hr9_favorable' => [
                'label' => 'HR-prone starter',
                'delta' => 0.04,
                'rationale' => 'Pitcher HR/9 is the single most predictive matchup stat for HR props; weight it above the others.',
            ],
            'bullpen_favorable' => [
                'label' => 'Weak bullpen',
                'delta' => 0.01,
                'rationale' => 'Modest lift — most HRs come off the starter, but a soft pen extends the tail into the late innings.',
            ],
            'park_hr_factor_favorable' => [
                'label' => 'Hitter-friendly park',
                'delta' => 0.02,
                'rationale' => 'HR park factors range roughly 0.85-1.20; a top-tier hitter park is worth ~2pp on the day.',
            ],
            'wind_out' => [
                'label' => 'Wind blowing out',
                'delta' => 0.03,
                'rationale' => 'Wind blowing out of a hitter-friendly park adds ~3pp to per-game HR rate on average.',
            ],
            'temperature_favorable' => [
                'label' => 'Warm temperature',
                'delta' => 0.01,
                'rationale' => 'Warmer air carries the ball further, but the effect is small vs. wind and matchup.',
            ],
            'matchup_notes_favorable' => [
                'label' => 'Eye-test aligned',
                'delta' => 0.02,
                'rationale' => 'Owner note carries a small extra weight — the founder catches things the boolean toggles miss.',
            ],
        ];
    }
}
