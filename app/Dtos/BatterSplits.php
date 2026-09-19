<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * BatterSplits — the batter's OPS / ISO broken out vs LHP and vs RHP for
 * the current MLB season. Produced by BatterSplitsService from the
 * StatsAPI statSplits endpoint (sitCodes=vl,vr).
 *
 * The propalytics-style HR score uses `relevantOps($pitcherHand)` to look
 * up the split that matches the opposing pitcher and rewards / penalises
 * the batter accordingly (e.g. a batter with .950 OPS vs LHP facing a LHP
 * is a much better target than his season line implies).
 *
 * Any missing split remains null — never zero. A zero would silently poison
 * the modifier ("<= 0.600 → -3"); null is treated as "no signal".
 */
final class BatterSplits implements Wireable
{
    public function __construct(
        public readonly ?float $opsVsLhp = null,
        public readonly ?float $opsVsRhp = null,
        public readonly ?float $isoVsLhp = null,
        public readonly ?float $isoVsRhp = null,
    ) {
    }

    /**
     * Return the OPS split for the opposing pitcher's hand — the value the
     * HR score modifier expects. Any hand other than 'L' or 'R' (typically
     * 'U' unknown) yields null so the score modifier stays neutral.
     */
    public function relevantOps(string $pitcherHand): ?float
    {
        return match ($pitcherHand) {
            'L' => $this->opsVsLhp,
            'R' => $this->opsVsRhp,
            default => null,
        };
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'opsVsLhp' => $this->opsVsLhp,
            'opsVsRhp' => $this->opsVsRhp,
            'isoVsLhp' => $this->isoVsLhp,
            'isoVsRhp' => $this->isoVsRhp,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];
        $f = fn (mixed $x): ?float => $x === null ? null : (float) $x;

        return new self(
            opsVsLhp: $f($v['opsVsLhp'] ?? null),
            opsVsRhp: $f($v['opsVsRhp'] ?? null),
            isoVsLhp: $f($v['isoVsLhp'] ?? null),
            isoVsRhp: $f($v['isoVsRhp'] ?? null),
        );
    }
}
