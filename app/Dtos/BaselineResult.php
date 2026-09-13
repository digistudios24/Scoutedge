<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * BaselineResult — user-scoped historical hit-rate for a set of factors.
 *
 * Powered by HistoricalBaselineService. Given a set of true-valued factor
 * keys (e.g. ['wind_out', 'platoon_advantage']), it carries the user's own
 * decided-flag hit rate on flags whose sport_data had ALL of those keys
 * set to true.
 *
 * ADR-003 / BR-002 — no cached aggregate; every instance is a live read of
 * the flags table. Never persist this DTO across requests.
 *
 * Implements Wireable so a Livewire component may hold a BaselineResult
 * as a public property. The wire boundary is a plain associative array.
 */
final readonly class BaselineResult implements Wireable
{
    public function __construct(
        public float $rate,
        public int $sample_size,
        public int $hit_count,
        public int $miss_count,
    ) {
    }

    // -----------------------------------------------------------------
    // Wireable — plain array round-trip.
    // -----------------------------------------------------------------

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'rate' => $this->rate,
            'sample_size' => $this->sample_size,
            'hit_count' => $this->hit_count,
            'miss_count' => $this->miss_count,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        return new self(
            rate: (float) ($value['rate'] ?? 0.0),
            sample_size: (int) ($value['sample_size'] ?? 0),
            hit_count: (int) ($value['hit_count'] ?? 0),
            miss_count: (int) ($value['miss_count'] ?? 0),
        );
    }
}
