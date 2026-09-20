<?php

declare(strict_types=1);

namespace App\Dtos;

use Livewire\Wireable;

/**
 * MlbLineup — the confirmed batting order for one MLB game, as posted by the
 * home / away clubhouse (usually 60-120 min before first pitch).
 *
 * "Confirmed" is the important word: this is who is actually starting,
 * batting in what order, NOT who is on the 26-man active roster. Rest
 * days, defensive replacements, late scratches, and last-minute
 * reshuffles all show up here first. TodaySlateService prefers this over
 * the 26-man filter whenever the lineup has been posted, so the slate
 * never carries a hitter who is on the bench tonight.
 *
 * Shape of each side (homePlayers / awayPlayers):
 *   [
 *     ['mlb_id' => int, 'name' => string, 'position' => ?string, 'lineup_spot' => int],
 *     ...  // usually 9 rows when the lineup is fully posted, 0 otherwise
 *   ]
 *
 * `lineup_spot` is 1-9 — the batting order. Extracted from StatsAPI's
 * `battingOrder` field (which may be posted as `"1"`, `"2"`, ... `"9"` or
 * as `"100"`, `"200"`, ... `"900"` — both are normalised here).
 *
 * Implements Livewire\Wireable so a Livewire component can hold an
 * instance on a public property without a serialization crash.
 */
final class MlbLineup implements Wireable
{
    /**
     * @param  array<int, array{mlb_id:int, name:string, position:?string, lineup_spot:int}>  $homePlayers
     * @param  array<int, array{mlb_id:int, name:string, position:?string, lineup_spot:int}>  $awayPlayers
     */
    public function __construct(
        public readonly int $gamePk,
        public readonly array $homePlayers = [],
        public readonly array $awayPlayers = [],
    ) {
    }

    /**
     * True when at least one side of the game has a posted lineup. The
     * filter in TodaySlateService is applied per-side, so a game with the
     * home lineup posted but the away not-yet-posted still gets partial
     * benefit — the home hitters filter to their 9, and the away side
     * falls back to the 26-man roster.
     */
    public function hasConfirmedLineup(): bool
    {
        return $this->homePlayers !== [] || $this->awayPlayers !== [];
    }

    /**
     * Return an mlbId → lineupSpot map for the requested side, so callers
     * can look up a batter's spot in O(1) without scanning the array.
     *
     * @return array<int, int>
     */
    public function lineupSpotMap(string $side): array
    {
        $rows = $side === 'home' ? $this->homePlayers : $this->awayPlayers;
        $out = [];
        foreach ($rows as $row) {
            $id = (int) ($row['mlb_id'] ?? 0);
            $spot = (int) ($row['lineup_spot'] ?? 0);
            if ($id > 0 && $spot >= 1 && $spot <= 9) {
                $out[$id] = $spot;
            }
        }
        return $out;
    }

    /**
     * Convert the DTO into a plain array Livewire can JSON-encode.
     *
     * @return array<string, mixed>
     */
    public function toLivewire(): array
    {
        return [
            'gamePk'      => $this->gamePk,
            'homePlayers' => $this->homePlayers,
            'awayPlayers' => $this->awayPlayers,
        ];
    }

    /**
     * Rebuild the DTO from a Livewire snapshot. Missing keys fall back to
     * safe defaults so a truncated payload still reconstructs cleanly.
     *
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $home = is_array($v['homePlayers'] ?? null) ? $v['homePlayers'] : [];
        $away = is_array($v['awayPlayers'] ?? null) ? $v['awayPlayers'] : [];

        return new self(
            gamePk:      (int) ($v['gamePk'] ?? 0),
            homePlayers: array_values($home),
            awayPlayers: array_values($away),
        );
    }
}
