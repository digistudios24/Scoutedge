<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflDefenseProfile — how permissive an NFL defense has been to a specific
 * offensive position group so far this season, produced by NflDefenseService
 * from ESPN's public team-statistics feed.
 *
 * The TD score's defense modifier uses `positionRank` to layer a signed
 * lift on top of the position base rate: worst defenses (rank 1-6) get a
 * +15, best defenses (rank 28-32) get a -10.
 *
 * Field convention:
 *   · positionRank        — 1 = WORST defense (most TDs allowed to this
 *                           position, i.e. best matchup for the offense),
 *                           32 = BEST defense. Nullable when ESPN's feed
 *                           doesn't carry per-position TD-allowed rankings
 *                           and the fallback ranking couldn't be derived.
 *   · tdsAllowedPerGame   — the raw stat behind the rank (season TDs
 *                           allowed / games played). Nullable for the same
 *                           reasons as `positionRank`.
 *
 * Purely a data envelope — no HTTP, no cache, no side effects. Values are
 * stamped by NflDefenseService::getDefenseForPosition(); tests new one up.
 */
final class NflDefenseProfile implements Wireable
{
    public function __construct(
        public readonly ?int $positionRank,
        public readonly ?float $tdsAllowedPerGame,
    ) {
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'positionRank'      => $this->positionRank,
            'tdsAllowedPerGame' => $this->tdsAllowedPerGame,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $rank = $v['positionRank'] ?? null;
        $tds  = $v['tdsAllowedPerGame'] ?? null;

        return new self(
            positionRank:      $rank === null ? null : (int) $rank,
            tdsAllowedPerGame: $tds  === null ? null : (float) $tds,
        );
    }
}
