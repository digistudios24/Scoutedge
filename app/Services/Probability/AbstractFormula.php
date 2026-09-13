<?php

namespace App\Services\Probability;

use App\Dtos\ProbabilityResult;
use App\Models\Flag;

/**
 * AbstractFormula — shared harness for per-sport rule-based probability formulas.
 *
 * BR-019. A concrete formula declares three things and nothing else:
 *   - a starting `baseRate()` (the sport's league-average probability for the
 *     prop family the engine currently scores);
 *   - a `cap()` (the ceiling — no matter how many factors align, we never
 *     claim more than this because base rates are themselves noisy priors);
 *   - a `factorMap()` that maps each `sport_data` boolean key to a lift
 *     (label + delta in probability points + rationale explaining why we
 *     believe that lift is real).
 *
 * The harness then:
 *   1. reads the flag's `sport_data` array (an owner-side snapshot, BR-017);
 *   2. for every key whose value is strictly `true`, applies the additive
 *      lift and records it as an applied modifier;
 *   3. caps the sum at `cap()`;
 *   4. formats a `breakdown` sentence for tooltips / audit.
 *
 * We use additive (not multiplicative) modifiers on purpose: they are easier
 * for a human to reason about ("wind out is worth 3 points"), easier to tune,
 * and easier to explain to a subscriber. If we ever need interactions we add
 * them as *explicit* new keys in `factorMap()` — never as hidden couplings.
 */
abstract class AbstractFormula
{
    /** The sport's starting probability before any modifier is applied. */
    abstract protected function baseRate(): float;

    /** The upper bound on the returned score, no matter how many factors align. */
    abstract protected function cap(): float;

    /**
     * The sport's factor lifts. Order in the map is the render order in the
     * `breakdown` string, so keep it stable across releases (subscribers
     * screenshot these).
     *
     * @return array<string, array{label: string, delta: float, rationale: string}>
     */
    abstract protected function factorMap(): array;

    public function compute(Flag $flag): ProbabilityResult
    {
        $baseRate = $this->baseRate();
        $sportData = is_array($flag->sport_data) ? $flag->sport_data : [];

        $applied = [];
        $running = $baseRate;

        foreach ($this->factorMap() as $key => $spec) {
            if (($sportData[$key] ?? null) !== true) {
                continue;
            }

            $applied[] = [
                'label' => $spec['label'],
                'delta' => (float) $spec['delta'],
                'rationale' => (string) $spec['rationale'],
            ];

            $running += (float) $spec['delta'];
        }

        $cap = $this->cap();
        $score = min($cap, max(0.0, $running));

        return new ProbabilityResult(
            score: $score,
            baseRate: $baseRate,
            modifiers: $applied,
            breakdown: $this->formatBreakdown($baseRate, $applied, $score, $running > $cap),
        );
    }

    /**
     * Format a single-line human breakdown, e.g.
     *   "12% base + wind out (+3%) + platoon (+3%) = 24% [capped at 70%]"
     *
     * Percentages are rounded to whole numbers for readability; the actual
     * `$score` on the DTO stays as a float for stats-page math.
     *
     * @param  array<int, array{label: string, delta: float, rationale: string}>  $modifiers
     */
    private function formatBreakdown(float $baseRate, array $modifiers, float $score, bool $wasCapped): string
    {
        $parts = [$this->pct($baseRate) . ' base'];

        foreach ($modifiers as $mod) {
            $sign = $mod['delta'] >= 0 ? '+' : '-';
            $parts[] = $mod['label'] . ' (' . $sign . $this->pct(abs($mod['delta'])) . ')';
        }

        $line = implode(' + ', $parts) . ' = ' . $this->pct($score);

        if ($wasCapped) {
            $line .= ' [capped at ' . $this->pct($this->cap()) . ']';
        }

        return $line;
    }

    private function pct(float $value): string
    {
        return (string) (int) round($value * 100) . '%';
    }
}
