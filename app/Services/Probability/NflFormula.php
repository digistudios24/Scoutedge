<?php

namespace App\Services\Probability;

/**
 * NflFormula — rule-based probability for an NFL "over X (yds/rec/TD)" flag.
 *
 * BR-019. Base rate 0.30 — NFL prop lines are noisier than NBA (16-game
 * season, opponent variance, weather) so the neutral prior sits slightly
 * below the NBA base. All four modifiers reflect the founder's process:
 * defense, snap trend, script, share trend.
 *
 * Cap 0.85 mirrors NBA — same reasoning, single-game variance is real even
 * when the setup is perfect.
 */
class NflFormula extends AbstractFormula
{
    protected function baseRate(): float
    {
        return 0.30;
    }

    protected function cap(): float
    {
        return 0.85;
    }

    protected function factorMap(): array
    {
        return [
            'opponent_def_favorable' => [
                'label' => 'Weak defensive matchup',
                'delta' => 0.05,
                'rationale' => 'Bottom-quartile defense vs the target position adds the largest single lift for NFL props.',
            ],
            'snap_trend_favorable' => [
                'label' => 'Rising snap share',
                'delta' => 0.04,
                'rationale' => 'Three-week snap trend up is a leading indicator that opportunity is catching up to talent.',
            ],
            'game_script_favorable' => [
                'label' => 'Favourable game script',
                'delta' => 0.04,
                'rationale' => 'A script that forces the target usage pattern (e.g. team trailing → passing) meaningfully lifts the over.',
            ],
            'share_trend_favorable' => [
                'label' => 'Rising target/touch share',
                'delta' => 0.05,
                'rationale' => 'Target/carry share is the closest thing NFL has to a leading indicator — weight it slightly above snap trend.',
            ],
        ];
    }
}
