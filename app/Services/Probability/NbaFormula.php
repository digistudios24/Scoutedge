<?php

namespace App\Services\Probability;

/**
 * NbaFormula — rule-based probability for an NBA "over X (pts/reb/ast/combo)" flag.
 *
 * BR-019. Base rate is 0.35: sportsbook props are lined so the "over" clears
 * roughly a third of the time before you look at the matchup. Our modifiers
 * are the extra edge the founder builds on top of that neutral line.
 *
 * Cap is 0.85 — NBA props hit far more often than MLB HR props because the
 * distribution of a scoring line is narrower and easier to project when
 * minutes and pace align.
 */
class NbaFormula extends AbstractFormula
{
    protected function baseRate(): float
    {
        // Sportsbook prop lines target ~50% but pricing + line movement +
        // vig leave the naive "over" cashing closer to 35% before any read.
        return 0.35;
    }

    protected function cap(): float
    {
        // Even with every factor aligned, we do not claim >85%: injuries,
        // early foul trouble, and blowouts inject variance that the toggles
        // cannot model.
        return 0.85;
    }

    protected function factorMap(): array
    {
        return [
            'opponent_dvp_favorable' => [
                'label' => 'Weak positional defense',
                'delta' => 0.06,
                'rationale' => 'Defense-vs-position is the strongest single signal for NBA props; a bottom-quartile matchup earns the heaviest lift.',
            ],
            'pace_favorable' => [
                'label' => 'Fast pace matchup',
                'delta' => 0.04,
                'rationale' => 'More possessions = more counting-stat opportunities; a top-quartile pace game adds ~4pp to over probability.',
            ],
            'rest_favorable' => [
                'label' => 'Well-rested',
                'delta' => 0.03,
                'rationale' => 'No back-to-back and 2+ days off tightens minutes and shot efficiency vs. a fatigued baseline.',
            ],
            'minutes_context_favorable' => [
                'label' => 'Heavy minutes projection',
                'delta' => 0.05,
                'rationale' => 'Injury/absence context that inflates the target minutes is the second-strongest signal after DvP.',
            ],
            'matchup_notes_favorable' => [
                'label' => 'Eye-test aligned',
                'delta' => 0.03,
                'rationale' => 'Owner note flags a scheme/coverage read the toggles cannot capture (e.g. switch-hunt target).',
            ],
        ];
    }
}
