<?php

namespace App\Services\Probability;

use App\Dtos\BatterProfile;
use App\Models\Flag;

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

    /**
     * Batter-level modifiers — appended to the game-level factors so every
     * hitter facing the same starter still gets a differentiated score
     * (BR-019 addendum). All lifts here are additive percentage points on
     * the running total, applied BEFORE the cap.
     *
     * The three signals are:
     *   · powerTier   — ISO-derived bucket (elite/plus/average/below/unknown)
     *   · handedness  — batter vs pitcher hand from `sport_data.pitcher_hand`
     *                   (falls back to 0 when the pitcher hand isn't stored)
     *   · lineupSpot  — 1-9, drives PA count and reliever exposure
     *
     * Zero-delta cases are DROPPED — the breakdown row is only emitted when
     * the modifier moves the score. This keeps the tooltip readable.
     *
     * @return array<int, array{label: string, delta: float, rationale: string}>
     */
    protected function batterModifiers(Flag $flag, ?BatterProfile $batter): array
    {
        if ($batter === null) {
            return [];
        }

        $mods = [];

        // 1) Power tier — the single biggest per-hitter differentiator.
        //    Thresholds mirror BatterProfile::powerTierFor().
        $powerRow = match ($batter->powerTier) {
            'elite' => [
                'label' => 'Elite power (ISO ≥ .250)',
                'delta' => 0.08,
                'rationale' => 'Top-decile ISO hitters carry a per-game HR probability roughly 60-80% above league average.',
            ],
            'plus' => [
                'label' => 'Plus power (ISO .200-.249)',
                'delta' => 0.05,
                'rationale' => 'Above-average ISO adds a real per-game HR edge without being elite territory.',
            ],
            'average' => [
                'label' => 'Average power (ISO .150-.199)',
                'delta' => 0.02,
                'rationale' => 'League-average power still nudges the score above the naive base.',
            ],
            default => null, // 'below' and 'unknown' → no row (spec: 0%).
        };
        if ($powerRow !== null) {
            $mods[] = $powerRow;
        }

        // 2) Handedness matchup — only when the pitcher hand is known.
        //    A switch-hitter always gets the platoon-side of the matchup, so
        //    they earn a smaller flat lift regardless of the pitcher's hand.
        $pitcherHand = $this->pitcherHandFor($flag);
        $bats = strtoupper($batter->bats);
        if ($pitcherHand !== null && $bats !== '') {
            if ($bats === 'S') {
                $mods[] = [
                    'label' => 'Switch-hitter platoon edge',
                    'delta' => 0.02,
                    'rationale' => 'Switch-hitters guarantee the opposite-handed side of the matchup vs either starter.',
                ];
            } elseif ($bats === 'L' && $pitcherHand === 'R') {
                $mods[] = [
                    'label' => 'Handedness edge (L vs R)',
                    'delta' => 0.03,
                    'rationale' => 'Left-handed hitters vs right-handed pitching is the archetypal HR platoon advantage.',
                ];
            } elseif ($bats === 'R' && $pitcherHand === 'L') {
                $mods[] = [
                    'label' => 'Handedness edge (R vs L)',
                    'delta' => 0.03,
                    'rationale' => 'Right-handed hitters vs left-handed pitching gets the same platoon lift as the mirror case.',
                ];
            }
            // Same-handed matchup → 0pp, no row.
        }

        // 3) Lineup spot — proxy for PA count and reliever exposure.
        if ($batter->lineupSpot !== null) {
            $spot = $batter->lineupSpot;
            if ($spot >= 1 && $spot <= 4) {
                $mods[] = [
                    'label' => 'Top-of-order (spot 1-4)',
                    'delta' => 0.02,
                    'rationale' => 'Top-of-order hitters average ~4.5 PA vs ~3.7 for the bottom third — more shots at a HR.',
                ];
            } elseif ($spot >= 7 && $spot <= 9) {
                $mods[] = [
                    'label' => 'Bottom-of-order (spot 7-9)',
                    'delta' => -0.02,
                    'rationale' => 'Bottom-of-order hitters get fewer PA and typically face fresh relievers in the late innings.',
                ];
            }
            // Spots 5-6 → 0pp, no row.
        }

        return $mods;
    }

    /**
     * Resolve the opposing starter's throwing hand for the given flag.
     *
     * Right now we look at `sport_data.pitcher_hand`: the flag form / today
     * slate writer can drop `'L'` or `'R'` there and the formula picks it up.
     * Any other value (missing, empty, unexpected) degrades gracefully to
     * null, and the handedness modifier is skipped rather than misapplied —
     * BR-019's "gracefully degrade to 0 when null" contract.
     */
    private function pitcherHandFor(Flag $flag): ?string
    {
        $data = is_array($flag->sport_data) ? $flag->sport_data : [];
        $hand = $data['pitcher_hand'] ?? null;
        if (! is_string($hand)) {
            return null;
        }
        $hand = strtoupper($hand);
        return in_array($hand, ['L', 'R'], true) ? $hand : null;
    }
}
