<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * UmpireProfile — season-level tendencies for the home-plate umpire of a
 * given MLB game, surfaced in the pick-analysis drawer's "Home Plate Umpire"
 * section and consumed by HrScoreService for a ±2 nudge.
 *
 * The three rate fields are 0..1 decimals (league avg K% ~0.22, BB% ~0.08,
 * BABIP ~0.292); the drawer formats them to one-decimal percent / three-
 * decimal baseball-rate shapes. tendencyTag is derived from K% ONLY per the
 * feature spec (strike-zone size is the dominant knob a hitter cares about):
 *
 *   PITCHER_FRIENDLY: K% ≥ 24.5
 *   NEUTRAL:          20.5 – 24.5
 *   HITTER_FRIENDLY:  K% ≤ 20.5
 *
 * sourceLabel captures the provenance the drawer renders as a sub-caption:
 *   · "StatsAPI live"           — live umpire-season endpoint returned data
 *   · "fixture · 2026 season"   — fell back to the seeded JSON fixture
 *                                  (first-season default while the live
 *                                  endpoint is unverified; see service
 *                                  docblock)
 *
 * Implements Wireable so TodaySlateService can carry an UmpireProfile on
 * each MLB game payload without Livewire refusing to serialize.
 */
final class UmpireProfile implements Wireable
{
    public const TAG_PITCHER_FRIENDLY = 'PITCHER_FRIENDLY';

    public const TAG_NEUTRAL = 'NEUTRAL';

    public const TAG_HITTER_FRIENDLY = 'HITTER_FRIENDLY';

    public function __construct(
        public readonly string $name,
        public readonly int $mlbId,
        public readonly float $kRate,
        public readonly float $bbRate,
        public readonly float $babipAllowed,
        public readonly int $gamesSample,
        public readonly string $tendencyTag,
        public readonly string $sourceLabel,
    ) {
    }

    /**
     * One-line coaching verdict for the drawer, keyed off tendencyTag.
     */
    public function verdict(): string
    {
        return match ($this->tendencyTag) {
            self::TAG_PITCHER_FRIENDLY => 'Big zone. Fade overs on contact-driven bats.',
            self::TAG_HITTER_FRIENDLY  => 'Tight zone. Walks + loud contact play up.',
            default                    => 'Average zone — no edge either way.',
        };
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'name'         => $this->name,
            'mlbId'        => $this->mlbId,
            'kRate'        => $this->kRate,
            'bbRate'       => $this->bbRate,
            'babipAllowed' => $this->babipAllowed,
            'gamesSample'  => $this->gamesSample,
            'tendencyTag'  => $this->tendencyTag,
            'sourceLabel'  => $this->sourceLabel,
            'verdict'      => $this->verdict(),
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            name:         (string) ($v['name']        ?? ''),
            mlbId:        (int)    ($v['mlbId']       ?? 0),
            kRate:        (float)  ($v['kRate']       ?? 0.0),
            bbRate:       (float)  ($v['bbRate']      ?? 0.0),
            babipAllowed: (float)  ($v['babipAllowed']?? 0.0),
            gamesSample:  (int)    ($v['gamesSample'] ?? 0),
            tendencyTag:  (string) ($v['tendencyTag'] ?? self::TAG_NEUTRAL),
            sourceLabel:  (string) ($v['sourceLabel'] ?? ''),
        );
    }
}
