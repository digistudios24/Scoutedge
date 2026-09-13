<?php

namespace App\Services\Probability;

use App\Dtos\ProbabilityResult;
use App\Enums\Sport;
use App\Models\Flag;

/**
 * ProbabilityEngine — dispatcher for the rule-based per-sport formulas.
 *
 * BR-019 (rule-based probability engine). This class does not itself compute
 * anything; it selects a per-sport formula and delegates. Adding a sport is a
 * two-step change: register a formula here, and amend BR-019 with the base
 * rate + cap + factor lifts. There is no configuration file, no ML, and no
 * external calls — every number is grep-able in a *Formula.php file.
 *
 * Fallback: an unsupported sport returns `ProbabilityResult::unsupported()`
 * (score = null) so callers can tell "no engine" apart from "engine ran and
 * said 0%".
 */
class ProbabilityEngine
{
    /**
     * Compute the probability that a flag will hit.
     *
     * The Flag model is a data carrier (BR-002); this method never mutates it.
     * The returned DTO is safe to cache in a Livewire component prop.
     */
    public function computeFor(Flag $flag): ProbabilityResult
    {
        // Read the raw column value first; only fall back to the cast attribute
        // when the raw isn't set. This lets us degrade gracefully if a future
        // migration adds a new sport enum value before a matching formula is
        // registered — the invalid-cast exception would otherwise crash the
        // Pick Card render for every subscriber.
        $raw = $flag->getRawOriginal('sport');
        if ($raw === null || $raw === '') {
            $raw = $flag->getAttributes()['sport'] ?? null;
        }

        $sport = $raw !== null
            ? (string) $raw
            : ($flag->sport instanceof Sport ? $flag->sport->value : '');

        return match ($sport) {
            Sport::MLB->value => (new MlbFormula())->compute($flag),
            Sport::NBA->value => (new NbaFormula())->compute($flag),
            Sport::NFL->value => (new NflFormula())->compute($flag),
            default => ProbabilityResult::unsupported($sport === '' ? 'unknown' : $sport),
        };
    }
}
