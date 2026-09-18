<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * BatterProfile — batter-level modifier inputs for the /today probability
 * formula.
 *
 * This DTO exists because the game-level factors (pitcher HR/9, park,
 * weather) are shared by every hitter facing the same pitcher, so without
 * batter-specific numbers every hitter on a team lands on the exact same
 * probability score. BatterProfile supplies the per-hitter power / lineup /
 * handedness signal the formula needs to differentiate them.
 *
 * It is *purely* a data envelope — no HTTP, no database, no side effects in
 * the constructor. Production is populated by PlayerStatsService::
 * getBatterProfile(); tests can new one up directly.
 *
 * Fields:
 *   · mlbId       — MLB StatsAPI person id
 *   · name        — batter's full name, display-ready
 *   · bats        — 'L' | 'R' | 'S' (switch)
 *   · slg         — season slugging % as a float 0.000–1.000, or null when
 *                   the batter has no season line yet (call-up, rookie)
 *   · iso         — isolated power (SLG − AVG), same nullability as slg
 *   · lineupSpot  — 1–9, null when the projected lineup isn't posted yet
 *   · powerTier   — ISO-derived bucket the formula multiplies by; one of
 *                   'elite' | 'plus' | 'average' | 'below' | 'unknown'
 *
 * powerTier thresholds (baked into powerTierFor()):
 *   iso >= .250          → elite
 *   iso in [.200, .250)  → plus
 *   iso in [.150, .200)  → average
 *   iso in [0,    .150)  → below
 *   iso === null         → unknown
 *
 * Implements Livewire\Wireable so a Livewire component (the /today slate
 * or a future flag form) can safely hold an instance on a public property
 * — Livewire refuses to serialize non-primitive property types without
 * these two hooks.
 */
final class BatterProfile implements Wireable
{
    /**
     * @param  string  $bats        'L' | 'R' | 'S'
     * @param  ?float  $slg         season slugging % (0.000–1.000)
     * @param  ?float  $iso         isolated power (SLG - AVG)
     * @param  ?int    $lineupSpot  1-9, null when unknown
     * @param  string  $powerTier   'elite' | 'plus' | 'average' | 'below' | 'unknown'
     */
    public function __construct(
        public readonly int $mlbId,
        public readonly string $name,
        public readonly string $bats,
        public readonly ?float $slg = null,
        public readonly ?float $iso = null,
        public readonly ?int $lineupSpot = null,
        public readonly string $powerTier = 'unknown',
    ) {
    }

    /**
     * Classify an ISO value into a power tier. Kept as a public static so
     * PlayerStatsService (and any future consumer) can call it without
     * having to duplicate the thresholds.
     *
     * A null ISO — no season line — is *unknown*, distinct from *below*:
     * we don't want to punish a call-up for lacking data the way we would
     * punish a proven light hitter.
     */
    public static function powerTierFor(?float $iso): string
    {
        if ($iso === null) {
            return 'unknown';
        }
        if ($iso >= 0.250) {
            return 'elite';
        }
        if ($iso >= 0.200) {
            return 'plus';
        }
        if ($iso >= 0.150) {
            return 'average';
        }
        if ($iso >= 0.0) {
            return 'below';
        }

        // Negative ISO shouldn't happen (AVG can't exceed SLG in any
        // universe StatsAPI reports), but we don't want to pretend it's a
        // rookie either — clamp to 'below' so the formula still applies a
        // real multiplier.
        return 'below';
    }

    /**
     * Convert the DTO into a plain array Livewire can JSON-encode on the
     * outgoing snapshot. Every readonly property round-trips.
     *
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'mlbId'      => $this->mlbId,
            'name'       => $this->name,
            'bats'       => $this->bats,
            'slg'        => $this->slg,
            'iso'        => $this->iso,
            'lineupSpot' => $this->lineupSpot,
            'powerTier'  => $this->powerTier,
        ];
    }

    /**
     * Rebuild the DTO from Livewire's stored snapshot. Missing keys fall
     * back to safe defaults (null / 'unknown') so a truncated payload
     * still reconstructs a valid object rather than throwing.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $slg = $v['slg'] ?? null;
        $iso = $v['iso'] ?? null;
        $lineupSpot = $v['lineupSpot'] ?? null;

        return new self(
            mlbId:      (int) ($v['mlbId'] ?? 0),
            name:       (string) ($v['name'] ?? ''),
            bats:       (string) ($v['bats'] ?? ''),
            slg:        $slg === null ? null : (float) $slg,
            iso:        $iso === null ? null : (float) $iso,
            lineupSpot: $lineupSpot === null ? null : (int) $lineupSpot,
            powerTier:  (string) ($v['powerTier'] ?? 'unknown'),
        );
    }
}
