<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * RecentForm — a compact "last N games" hitting slice for a single MLB
 * batter, produced by RecentFormService from the StatsAPI gameLog endpoint.
 *
 * The propalytics-style HR score consumes this to reward hitters who have
 * gone deep in the recent past — a hitter with 3 HR in the last 10 games
 * gets a bigger score bump than one with none, even before the season
 * numbers are considered.
 *
 * Purely a data envelope — no HTTP, no cache, no side effects here. Values
 * are stamped by RecentFormService::getRecentForm(); tests can new one up
 * directly.
 *
 * Fields:
 *   · hrCount       — HR total across the returned game logs
 *   · gamesCounted  — how many game rows the total was aggregated over
 *                     (may be < N if the batter was injured / rested)
 *   · recentSlg     — aggregate slugging % over the same window, or null
 *                     when the window is empty or lacks numeric fields
 */
final class RecentForm implements Wireable
{
    public function __construct(
        public readonly int $hrCount,
        public readonly int $gamesCounted,
        public readonly ?float $recentSlg = null,
    ) {
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'hrCount'      => $this->hrCount,
            'gamesCounted' => $this->gamesCounted,
            'recentSlg'    => $this->recentSlg,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];
        $slg = $v['recentSlg'] ?? null;

        return new self(
            hrCount:      (int) ($v['hrCount'] ?? 0),
            gamesCounted: (int) ($v['gamesCounted'] ?? 0),
            recentSlg:    $slg === null ? null : (float) $slg,
        );
    }
}
