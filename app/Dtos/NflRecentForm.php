<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflRecentForm — compact "last N games" TD slice for a single NFL player,
 * produced by NflRecentFormService from ESPN's public athlete gamelog feed.
 *
 * The TD score's recent-form modifier rewards players who have found the
 * end zone recently — 2+ TDs in the last 3 games is a stronger signal than
 * a stale season average. Small NFL samples (17-game season) mean we look
 * at 3 games instead of the 10-game MLB window.
 *
 * Purely a data envelope — no HTTP, no cache, no side effects. Values are
 * stamped by NflRecentFormService::getRecentTds(); tests can new one up
 * directly.
 *
 * Fields:
 *   · tdCount       — TD total across the returned game logs (receiving +
 *                     rushing for skill positions; rushing only for QB)
 *   · gamesCounted  — how many game rows the total was aggregated over
 *                     (may be < N if the player was inactive / injured)
 */
final class NflRecentForm implements Wireable
{
    public function __construct(
        public readonly int $tdCount,
        public readonly int $gamesCounted,
    ) {
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'tdCount'      => $this->tdCount,
            'gamesCounted' => $this->gamesCounted,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        return new self(
            tdCount:      (int) ($v['tdCount'] ?? 0),
            gamesCounted: (int) ($v['gamesCounted'] ?? 0),
        );
    }
}
