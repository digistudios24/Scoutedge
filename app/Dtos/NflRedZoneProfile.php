<?php

namespace App\Dtos;

use Livewire\Wireable;

/**
 * NflRedZoneProfile — season-long red-zone usage profile for a single NFL
 * player, produced by NflRedZoneService.
 *
 * Red-zone touches (targets inside the opponent's 20 for pass-catchers,
 * carries inside the opponent's 20 for ball carriers) are the single most
 * predictive stat for anytime-TD props. A WR with 3 red-zone targets per
 * game outscores a WR with 12 total targets and 0 red-zone targets by a
 * wide margin. The TD score's red-zone modifier layers a signed lift on
 * top of the position base rate using totalRzTouches as the trigger.
 *
 * Data provenance note:
 *   ESPN's free public feeds do NOT reliably expose per-player red-zone
 *   TARGET / CARRY splits. NflRedZoneService therefore DEGRADES to a
 *   career-to-date PROXY computed from the gamelog endpoint: receiving
 *   TDs per game and rushing TDs per game, scaled by a fixed conversion
 *   factor (roughly the inverse of the league-wide red-zone touch → TD
 *   conversion rate) to land in the same numeric range a real feed would.
 *   The proxy is noisy but directionally right — an RB scoring 1 TD/g is
 *   getting real red-zone volume, a WR with 0 TDs over 4 games isn't.
 *
 * Fields:
 *   · espnId            — the athlete this profile belongs to (correlator
 *                         only; not used inside scoring)
 *   · rzTargetsPerGame  — approximate red-zone targets per game (nullable
 *                         when the player has no receiving usage)
 *   · rzCarriesPerGame  — approximate red-zone carries per game (nullable
 *                         when the player has no rushing usage)
 *   · totalRzTouches    — rzTargetsPerGame + rzCarriesPerGame, or 0.0 when
 *                         both components are null. The TD score modifier
 *                         reads this field directly.
 *
 * Purely a data envelope — no HTTP, no cache, no side effects. Values are
 * stamped by NflRedZoneService::getProfileFor(); tests new one up.
 */
final class NflRedZoneProfile implements Wireable
{
    public function __construct(
        public readonly int $espnId,
        public readonly ?float $rzTargetsPerGame,
        public readonly ?float $rzCarriesPerGame,
        public readonly float $totalRzTouches,
        // Play-by-play fields (source 'pbp'); null on the box-score proxy.
        public readonly ?float $xtdPerGame = null,
        public readonly ?float $xtdShare = null,
        public readonly ?float $glPerGame = null,
        public readonly ?float $glShare = null,
        public readonly ?float $xtdPerGameRecent = null,
        public readonly ?float $xtdShareRecent = null,
        public readonly int $gamesPlayed = 0,
        public readonly int $goalLineCarries = 0,
        public readonly string $source = 'proxy',
    ) {
    }

    public function isPlayByPlay(): bool
    {
        return $this->source === 'pbp';
    }

    /** @return array<string, mixed> */
    public function toLivewire(): array
    {
        return [
            'espnId'           => $this->espnId,
            'rzTargetsPerGame' => $this->rzTargetsPerGame,
            'rzCarriesPerGame' => $this->rzCarriesPerGame,
            'totalRzTouches'   => $this->totalRzTouches,
            'xtdPerGame'       => $this->xtdPerGame,
            'xtdShare'         => $this->xtdShare,
            'glPerGame'        => $this->glPerGame,
            'glShare'          => $this->glShare,
            'xtdPerGameRecent' => $this->xtdPerGameRecent,
            'xtdShareRecent'   => $this->xtdShareRecent,
            'gamesPlayed'      => $this->gamesPlayed,
            'goalLineCarries'  => $this->goalLineCarries,
            'source'           => $this->source,
        ];
    }

    /**
     * @param  array<string, mixed>  $value
     */
    public static function fromLivewire($value): self
    {
        $v = is_array($value) ? $value : [];

        $tgt = $v['rzTargetsPerGame'] ?? null;
        $car = $v['rzCarriesPerGame'] ?? null;

        return new self(
            espnId:           (int) ($v['espnId'] ?? 0),
            rzTargetsPerGame: $tgt === null ? null : (float) $tgt,
            rzCarriesPerGame: $car === null ? null : (float) $car,
            totalRzTouches:   (float) ($v['totalRzTouches'] ?? 0.0),
            xtdPerGame:       isset($v['xtdPerGame']) ? (float) $v['xtdPerGame'] : null,
            xtdShare:         isset($v['xtdShare']) ? (float) $v['xtdShare'] : null,
            glPerGame:        isset($v['glPerGame']) ? (float) $v['glPerGame'] : null,
            glShare:          isset($v['glShare']) ? (float) $v['glShare'] : null,
            xtdPerGameRecent: isset($v['xtdPerGameRecent']) ? (float) $v['xtdPerGameRecent'] : null,
            xtdShareRecent:   isset($v['xtdShareRecent']) ? (float) $v['xtdShareRecent'] : null,
            gamesPlayed:      (int) ($v['gamesPlayed'] ?? 0),
            goalLineCarries:  (int) ($v['goalLineCarries'] ?? 0),
            source:           (string) ($v['source'] ?? 'proxy'),
        );
    }
}
