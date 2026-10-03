<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflUsageTrend — rolling snap-share and target-share with season baselines.
 *
 * The pick-analysis drawer renders this as two mini horizontal bars with a
 * trend arrow comparing the last-3-game average to the season average.
 * Snap share is the single best predictor of fantasy / prop opportunity;
 * target share layers "how much of the passing-game pie" on top for
 * receivers.
 *
 * Data provenance note:
 *   ESPN's free public feeds do NOT reliably expose per-player SNAP COUNTS
 *   (the offensiveSnaps field only ships on individual box-score events,
 *   not on the aggregated gamelog). NflUsageTrendService therefore
 *   DEGRADES to a position-weighted PROXY computed from touches on the
 *   same gamelog endpoint NflRecentFormService uses — passing attempts
 *   for QBs, carries + receptions for RBs, targets for WR/TE — normalised
 *   to a reasonable per-position elite workload so the bars span a
 *   sensible 0..1 range. Target share is approximated by player targets
 *   divided by a league-avg team pass volume (~32/g).
 *
 *   The proxy is noisy but directionally right. A WR averaging 8 targets
 *   is a full-time starter; a WR averaging 1 target is not. Callers
 *   should treat these as role indicators, not raw PFF snap counts.
 *
 * Fields:
 *   · snapShareL3        — proxy snap share averaged over the last 3 games (0..1)
 *   · snapShareSeason    — proxy snap share averaged over the full gamelog (0..1)
 *   · targetShareL3      — targets / 32 averaged over the last 3 games;
 *                           null for QBs or anyone with zero receiving usage
 *   · targetShareSeason  — season-long equivalent, same null semantics
 *   · gamesSample        — number of events the season averages used
 */
final class NflUsageTrend implements Wireable
{
    public function __construct(
        public readonly float $snapShareL3,
        public readonly float $snapShareSeason,
        public readonly ?float $targetShareL3,
        public readonly ?float $targetShareSeason,
        public readonly int $gamesSample,
    ) {}

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'snapShareL3'       => $this->snapShareL3,
            'snapShareSeason'   => $this->snapShareSeason,
            'targetShareL3'     => $this->targetShareL3,
            'targetShareSeason' => $this->targetShareSeason,
            'gamesSample'       => $this->gamesSample,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $tgtL3 = $v['targetShareL3']     ?? null;
        $tgtS  = $v['targetShareSeason'] ?? null;

        return new self(
            snapShareL3:       (float) ($v['snapShareL3'] ?? 0.0),
            snapShareSeason:   (float) ($v['snapShareSeason'] ?? 0.0),
            targetShareL3:     $tgtL3 === null ? null : (float) $tgtL3,
            targetShareSeason: $tgtS  === null ? null : (float) $tgtS,
            gamesSample:       (int) ($v['gamesSample'] ?? 0),
        );
    }
}
